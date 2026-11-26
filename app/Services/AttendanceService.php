<?php

namespace App\Services;

use App\Models\AttendanceLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Office;
use App\Models\PolicyRule;
use App\Models\Shift;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AttendanceService
{
    public function __construct(
        protected LeaveService $leave,
        protected RuleEngine $rules,
    ) {}

    /**
     * Record a clock in/out event from a check-in button press.
     * Determines type (in/out) automatically and computes late/early status.
     *
     * @return array{log: AttendanceLog, type: string, status: string}
     */
    public function record(Employee $employee, Office $office, array $meta = []): array
    {
        $this->assertInsideGeofence($employee, $office, $meta);

        // Server-authoritative time — never trust the device clock
        $now = Carbon::now($office->company?->tz() ?? config('app.timezone'));
        $workDate = $this->workDateFor($employee, $now);

        // Determine whether this scan is a clock-in or clock-out:
        // if the last event today was an "in", this one is an "out", else "in".
        // whereDate, not a plain equality: work_date is cast to a date, so the
        // value written carries a 00:00:00 time on any engine without a real
        // DATE type. MySQL truncates it, SQLite does not — matching on the date
        // itself works on both.
        // Only in/out decide what comes next. Without the whereIn, a break taken
        // after checking in would leave 'break_end' as the last punch, and the
        // next press would be read as a fresh check-in — quietly starting a
        // second attendance stretch and losing the whole morning's pairing.
        $lastToday = AttendanceLog::where('employee_id', $employee->id)
            ->whereDate('work_date', $workDate)
            ->whereIn('type', ['in', 'out'])
            ->orderByDesc('scanned_at')
            ->first();

        $type = ($lastToday && $lastToday->type === 'in') ? 'out' : 'in';

        $status = $this->determineStatus($type, $now, $employee, $workDate);

        $log = AttendanceLog::create([
            'company_id'  => $employee->company_id,
            'employee_id' => $employee->id,
            'office_id'   => $office->id,
            'type'        => $type,
            'scanned_at'  => $now,
            'work_date'   => $workDate,
            'status'      => $status,
            'source'      => $meta['source'] ?? 'pwa',
            'latitude'    => $meta['latitude'] ?? null,
            'longitude'   => $meta['longitude'] ?? null,
            'ip_address'  => $meta['ip_address'] ?? null,
            // B2.7. Null when the caller said nothing — which every web-portal
            // and kiosk punch does, and which is not the same claim as false.
            'location_mocked' => $meta['location_mocked'] ?? null,
            'device_rooted'   => $meta['device_rooted'] ?? null,
            'device_emulator' => $meta['device_emulator'] ?? null,
        ]);

        $this->runPunchRules($employee, $log, $now);

        return ['log' => $log, 'type' => $type, 'status' => $status];
    }

    /**
     * Refuse a punch made outside the office, when the company asks for that.
     *
     * Off unless `enforce_geofence` is set, and off by default. The product's
     * premise is that people clock in from their own phone — the coordinates
     * are a record, not a gate — so switching this on is a deliberate change of
     * policy and not a default anybody backs into.
     *
     * Three things exempt a punch even when enforcement is on, and each is the
     * difference between a control and an obstacle:
     *
     *  - An employee whose work mode is WFH or hybrid. Fencing somebody to an
     *    office they were told not to come to is simply a bug.
     *  - An office with no coordinates set. There is no fence to be outside of,
     *    and refusing everybody at a branch whose address was never geocoded
     *    would take that branch offline.
     *  - A punch that arrived with no coordinates — services off, permission
     *    refused, no signal indoors. Refusing these would make the feature a
     *    denial-of-service on anybody whose phone cannot see the sky, and the
     *    missing location is itself recorded on the punch for HR to look at.
     *
     * @throws \RuntimeException when the punch is outside the fence
     */
    protected function assertInsideGeofence(Employee $employee, Office $office, array $meta): void
    {
        $fence = $this->geofenceFor($employee, $office);

        if ($fence === null) {
            return;
        }

        $lat = $meta['latitude'] ?? null;
        $lng = $meta['longitude'] ?? null;

        if ($lat === null || $lng === null) {
            return;
        }

        $distance = $this->metresBetween(
            (float) $lat,
            (float) $lng,
            $fence['latitude'],
            $fence['longitude'],
        );

        if ($distance > $fence['radius']) {
            throw new \RuntimeException(__('attendance.outside_geofence', [
                'distance' => self::formatDistance($distance),
                'office'   => $fence['office'],
                'radius'   => $fence['radius'],
            ]));
        }
    }

    /**
     * The fence this employee is actually judged against, or null when none
     * applies (B2.5).
     *
     * **Extracted so the rule has one definition.** The API hands this to the
     * app so the Clock screen can say what is required *before* somebody taps,
     * and check the distance itself rather than spending a round trip to be
     * told. That is only safe while the description and the enforcement agree
     * exactly — two copies of "does the fence apply to this person" would drift
     * the first time an exemption changed, and the app would confidently refuse
     * a punch the server would have taken.
     *
     * The three exemptions are the ones documented on [assertInsideGeofence],
     * and returning null for each is what keeps the app quiet about a rule that
     * does not apply to the person reading it: a home worker told they are two
     * kilometres from an office they were instructed not to attend is exactly
     * the bug that comment warns about.
     *
     * @return array{office: string, latitude: float, longitude: float, radius: int}|null
     */
    public function geofenceFor(Employee $employee, ?Office $office): ?array
    {
        if ($office === null || ! $office->company?->policy('enforce_geofence')) {
            return null;
        }

        if (in_array($employee->work_mode, ['wfh', 'hybrid'], true)) {
            return null;
        }

        if ($office->latitude === null || $office->longitude === null) {
            return null;
        }

        return [
            'office'    => (string) $office->name,
            'latitude'  => (float) $office->latitude,
            'longitude' => (float) $office->longitude,
            'radius'    => (int) ($office->geofence_radius ?: 100),
        ];
    }

    /**
     * "80m", "2.3km", "11688km" — the same rounding the app uses, because the
     * two can show the same distance minutes apart and must not disagree.
     *
     * **Three bands, not two.** A tenth of a kilometre is useful at 2.3km and
     * absurd at 11688.3km, which is what a plain `round(…, 1)` produced the
     * first time somebody tested from the other side of the world. Precision
     * that outruns the question it answers reads as a broken number.
     */
    public static function formatDistance(float $metres): string
    {
        if ($metres < 1000) {
            return round($metres) . 'm';
        }

        $km = $metres / 1000;

        return ($km < 10 ? round($km, 1) : round($km)) . 'km';
    }

    /**
     * Great-circle distance in metres.
     *
     * Haversine on a spherical earth. Accurate to a few metres over the
     * distances a geofence cares about, which is well inside the error of the
     * phone GPS producing the reading in the first place — a more exact
     * ellipsoidal formula would be false precision.
     */
    public function metresBetween(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6_371_000;

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * How far back a punch made offline may reach (B2.4).
     *
     * Two days covers a night shift whose phone had no signal, a weekend away
     * from coverage, and a handset that stayed in a bag. Past that the claim is
     * old enough that somebody should look at it, and A4.13 exists for exactly
     * that — a regularisation carries a reason and a decision, which a silently
     * back-dated punch does not.
     *
     * It is also the bound on the one thing this feature gives up. An offline
     * punch is stamped from the device, so a person who moves their clock can
     * move the time; capping it means they can move it by at most this much,
     * and the row says `mobile_offline` for anyone reading afterwards.
     */
    public const OFFLINE_MAX_AGE_HOURS = 48;

    /**
     * Record a punch that was made with no signal and delivered later (B2.4).
     *
     * **This is the one place the device clock is trusted, and only just.** The
     * alternative is worse: stamping it at the moment it arrives would file a
     * 09:00 check-in as 17:00 and hand payroll a number that is simply wrong.
     * So the claimed time is taken, bounded, and labelled.
     *
     * Three things keep it honest:
     *
     *  - `source` is `mobile_offline`, so every report, export and history
     *    screen can tell it from a punch the server timed itself.
     *  - The delivery delay is written to `notes`, which is what a reader wants
     *    to know first: how long this sat on a handset before anyone saw it.
     *  - Anything in the future, or older than OFFLINE_MAX_AGE_HOURS, is
     *    refused rather than clamped. A clamped time is a wrong time that looks
     *    right.
     *
     * The type is still the server's decision, not the app's — but inferred
     * from the punches *before this moment* rather than from the last of the
     * day, because a queued punch is being slotted into a sequence rather than
     * appended to it.
     *
     * Delivering the same punch twice returns the row already written instead
     * of a second one. A queue retries whenever a connection is flaky, which is
     * precisely when this feature is in use, and attendance is append-only —
     * a duplicate could only ever be voided, never removed.
     *
     * @return array{log: AttendanceLog, type: string, duplicate: bool}
     * @throws \RuntimeException when the claimed time is not acceptable
     */
    public function recordQueued(Employee $employee, Office $office, Carbon $at, array $meta = []): array
    {
        $timezone = $office->company?->tz() ?? config('app.timezone');
        $now      = Carbon::now($timezone);
        $at       = $at->copy()->setTimezone($timezone);

        if ($at->greaterThan($now)) {
            throw new \RuntimeException(__('attendance.punch_in_future'));
        }

        if ($at->diffInHours($now) > self::OFFLINE_MAX_AGE_HOURS) {
            throw new \RuntimeException(__('attendance.punch_too_old', [
                'hours' => self::OFFLINE_MAX_AGE_HOURS,
            ]));
        }

        $workDate = $this->workDateFor($employee, $at);

        // Same person, same moment, same day — this punch has already landed.
        // Matching on the exact timestamp is safe because it came from the
        // device and is repeated verbatim on every retry.
        $existing = AttendanceLog::where('employee_id', $employee->id)
            ->whereDate('work_date', $workDate)
            ->where('scanned_at', $at)
            ->whereIn('type', ['in', 'out'])
            ->first();

        if ($existing) {
            return ['log' => $existing, 'type' => $existing->type, 'duplicate' => true];
        }

        $this->assertInsideGeofence($employee, $office, $meta);

        // What came *before* this moment decides the direction. record() reads
        // the last punch of the day, which is right for a button pressed in
        // sequence and wrong for one being slotted in behind later arrivals.
        $preceding = AttendanceLog::where('employee_id', $employee->id)
            ->whereDate('work_date', $workDate)
            ->whereIn('type', ['in', 'out'])
            ->where('scanned_at', '<', $at)
            ->orderByDesc('scanned_at')
            ->first();

        $type = ($preceding && $preceding->type === 'in') ? 'out' : 'in';

        $log = AttendanceLog::create([
            'company_id'  => $employee->company_id,
            'employee_id' => $employee->id,
            'office_id'   => $office->id,
            'type'        => $type,
            'scanned_at'  => $at,
            'work_date'   => $workDate,
            'status'      => $this->determineStatus($type, $at, $employee, $workDate),
            'source'      => 'mobile_offline',
            'latitude'    => $meta['latitude'] ?? null,
            'longitude'   => $meta['longitude'] ?? null,
            'ip_address'  => $meta['ip_address'] ?? null,
            // Recorded per punch, not per sync: a queue can hold one fix taken
            // with a spoofer running and the next taken without it (B2.7).
            'location_mocked' => $meta['location_mocked'] ?? null,
            'device_rooted'   => $meta['device_rooted'] ?? null,
            'device_emulator' => $meta['device_emulator'] ?? null,
            'notes'       => sprintf(
                'Recorded offline at %s, delivered %s (%s later).',
                $at->format('H:i'),
                $now->format('H:i'),
                $this->humanGap($at, $now),
            ),
        ]);

        $this->runPunchRules($employee, $log, $at);

        return ['log' => $log, 'type' => $type, 'duplicate' => false];
    }

    /** "3h 20m", for the delivery delay on an offline punch's note. */
    protected function humanGap(Carbon $from, Carbon $to): string
    {
        $minutes = (int) round($from->diffInMinutes($to));

        if ($minutes < 60) {
            return $minutes . 'm';
        }

        $hours = intdiv($minutes, 60);
        $rest  = $minutes % 60;

        return $rest === 0 ? $hours . 'h' : sprintf('%dh %dm', $hours, $rest);
    }

    /**
     * Start or end a break (A4.15).
     *
     * Refuses rather than guesses when the day is not in a state where a break
     * makes sense — off the clock, or ending a break nobody started. A break
     * marker with no partner is worse than no marker at all: workedMinutes has
     * to discard it, so the employee sees a button that appeared to work and a
     * total that did not change.
     *
     * @return array{log: AttendanceLog, type: string}
     * @throws \RuntimeException when the break would not make sense
     */
    public function recordBreak(Employee $employee, Office $office, array $meta = []): array
    {
        $now = Carbon::now($office->company?->tz() ?? config('app.timezone'));
        $workDate = $this->workDateFor($employee, $now);

        $state = $this->breakState($employee, $workDate);

        if (! $state['clocked_in']) {
            throw new \RuntimeException(__('attendance.not_clocked_in'));
        }

        $type = $state['on_break'] ? 'break_end' : 'break_start';

        $log = AttendanceLog::create([
            'company_id'  => $employee->company_id,
            'employee_id' => $employee->id,
            'office_id'   => $office->id,
            'type'        => $type,
            'scanned_at'  => $now,
            'work_date'   => $workDate,
            // Breaks are not early or late — there is nothing to judge them
            // against, and reusing the in/out statuses here would put a
            // meaningless "late" badge on a lunch break.
            'status'      => 'ontime',
            'source'      => $meta['source'] ?? 'button',
            'latitude'    => $meta['latitude'] ?? null,
            'longitude'   => $meta['longitude'] ?? null,
            'ip_address'  => $meta['ip_address'] ?? null,
            // A break is a punch like any other, and a spoofed one is worth the
            // same second look (B2.7).
            'location_mocked' => $meta['location_mocked'] ?? null,
            'device_rooted'   => $meta['device_rooted'] ?? null,
            'device_emulator' => $meta['device_emulator'] ?? null,
        ]);

        return ['log' => $log, 'type' => $type];
    }

    /**
     * Whether the employee is currently clocked in, and whether they are on a
     * break — the two facts the portal button needs to label itself.
     *
     * @return array{clocked_in: bool, on_break: bool, break_started_at: ?Carbon}
     */
    public function breakState(Employee $employee, ?string $workDate = null): array
    {
        $workDate ??= $this->workDateFor($employee, Carbon::now(
            $employee->company?->tz() ?? config('app.timezone'),
        ));

        $logs = AttendanceLog::where('employee_id', $employee->id)
            ->whereDate('work_date', $workDate)
            ->orderBy('scanned_at')
            ->get();

        $clockedIn = false;
        $onBreak = false;
        $breakStartedAt = null;

        foreach ($logs as $log) {
            match ($log->type) {
                // Checking out ends any break that was still open: whatever the
                // employee did between the two, they are off the clock now.
                'in'          => $clockedIn = true,
                'out'         => [$clockedIn, $onBreak, $breakStartedAt] = [false, false, null],
                'break_start' => [$onBreak, $breakStartedAt] = [true, $log->scanned_at],
                'break_end'   => [$onBreak, $breakStartedAt] = [false, null],
                default       => null,
            };
        }

        return [
            'clocked_in'       => $clockedIn,
            'on_break'         => $onBreak,
            'break_started_at' => $breakStartedAt,
        ];
    }

    /**
     * Enter a punch on somebody's behalf, for a moment that has already passed.
     *
     * Everything HR needs when the button was not pressed: a forgotten
     * check-out, a badge that failed, a day worked off-site. It differs from
     * record() in three ways that all matter.
     *
     * The time is supplied rather than taken from the clock, so status is
     * judged against the shift as it was at that moment — a 09:40 entry keyed
     * in at 16:00 is 'late', not 'ontime'.
     *
     * The type is supplied rather than inferred. record() alternates in/out
     * from the last punch of the day, which is right for a button pressed in
     * sequence and wrong for a row being slotted into a gap.
     *
     * And the reason is required. A manual punch is the one kind a reader has
     * no other way to explain, so it carries its justification on the row and
     * into the trail.
     *
     * Who did it is not a parameter: AttendanceLog's created hook stamps the
     * signed-in user onto the audit event for every punch, however it arrived,
     * and a second way of saying the same thing could disagree with the first.
     */
    public function recordManual(
        Employee $employee,
        Office $office,
        string $type,
        Carbon $at,
        string $reason,
    ): AttendanceLog {
        $workDate = $this->workDateFor($employee, $at);

        $log = AttendanceLog::create([
            'company_id'  => $employee->company_id,
            'employee_id' => $employee->id,
            'office_id'   => $office->id,
            'type'        => $type,
            'scanned_at'  => $at,
            'work_date'   => $workDate,
            'status'      => $this->determineStatus($type, $at, $employee, $workDate),
            // 'manual' is what tells every later reader — reports, exports, the
            // employee's own history — that a person keyed this in rather than
            // a device recording it.
            'source'      => 'manual',
            'ip_address'  => request()?->ip(),
            'notes'       => $reason,
        ]);

        $this->runPunchRules($employee, $log, $at);

        return $log;
    }

    /**
     * What a day was, in one word.
     *
     * Turning up wins over every reason not to: somebody who books the day off
     * and comes in anyway worked, and the record has to say so. Absence is only
     * ever claimed for a day the company works, nobody planned off, and the
     * employee neither booked nor showed.
     *
     * Lives here rather than on a controller because two endpoints now answer
     * this question — a person's own history, and their manager's view of the
     * team — and two copies would eventually disagree about what "absent"
     * means for the same day.
     */
    public function dayStatus(
        bool $hasPunches,
        bool $onLeave,
        bool $isHoliday,
        bool $isDayOff,
        bool $isWorkingDay,
    ): string {
        return match (true) {
            $hasPunches     => 'present',
            $onLeave        => 'leave',
            $isHoliday      => 'holiday',
            $isDayOff       => 'day_off',
            ! $isWorkingDay => 'weekend',
            default         => 'absent',
        };
    }

    /**
     * One row per day for one employee, across a date range.
     *
     * The shape somebody actually asks their attendance in — did I get in, when
     * did I go to lunch, how long was I here — and the third place it was about
     * to be written. `Api\AttendanceController::history` built it inline, and
     * `TeamAttendance::forDate` builds the transpose of it: one team across one
     * date. A web screen with its own copy would have made three answers to
     * "what was this day", which is the drift `dayStatus()` was lifted out of a
     * controller to prevent. Both callers go through here now.
     *
     * Times come back as Carbon rather than formatted strings. The API renders
     * them ISO8601 and a Blade table renders them as a wall clock, so a service
     * that picked one would force the other to parse its own output.
     *
     * `break_minutes` is what was **punched**, so a day with three breaks sums
     * them and one left open at check-out is discarded — see
     * [punchedBreakMinutes]. It is not the shift's nominal break: that is a
     * payroll question, and [overtimeFor] is what answers it.
     *
     * **Side effect worth knowing about:** the employee's `shiftAssignments`
     * relation is replaced with only the rows inside the window, because
     * [Employee::shiftOn] reads the loaded relation when there is one and would
     * otherwise fire a query per day — 92 of them on a full-range detail page.
     * Every date this method asks about is inside that window. A caller that
     * goes on to ask `shiftOn()` about a date outside it must re-load the
     * relation first.
     *
     * @return Collection<int, array{
     *     date: string, weekday: string, status: string, late: bool,
     *     early_leave: bool, first_in: ?Carbon, last_out: ?Carbon,
     *     break_start: ?Carbon, break_end: ?Carbon, break_minutes: int,
     *     worked_minutes: int, punches: int, holiday: ?string, shift: ?Shift,
     *     remarks: ?string,
     * }>
     */
    public function dayRows(Employee $employee, string $from, string $to): Collection
    {
        $employee->loadMissing(['department.shift', 'shiftOverride']);

        // between(), never whereBetween() — trap 1. `date` is a date cast and
        // every engine but MySQL stores it as a midnight timestamp, so the
        // string comparison drops the last day of the range.
        $assignments = $employee->shiftAssignments()
            ->between($from, $to)
            ->with('shift')
            ->get();

        $employee->setRelation('shiftAssignments', $assignments);

        $logs = AttendanceLog::where('employee_id', $employee->id)
            ->forDates($from, $to)
            ->orderBy('scanned_at')
            ->get()
            ->groupBy(fn (AttendanceLog $log) => $log->work_date->toDateString());

        // The calendar facts for the whole window in one pass each, rather than
        // a query per day. namedBetween() in particular reads every holiday the
        // company has, because a recurring one has to be projected onto the
        // year — calling it inside the loop would read them all again daily.
        $working  = array_flip($this->leave->workingDatesBetween($employee->company, $from, $to));
        $holidays = $employee->company
            ? Holiday::namedBetween($employee->company_id, $from, $to)
            : [];
        $onLeave = array_flip(
            $this->leave->leaveDatesByEmployee($employee->company_id, $from, $to)[$employee->id] ?? []
        );
        $daysOff = $assignments->where('is_day_off', true)
            ->map(fn ($a) => $a->date->toDateString())
            ->flip();

        $rows = collect();
        $last = Carbon::parse($to);

        for ($day = Carbon::parse($from); $day->lte($last); $day->addDay()) {
            $date    = $day->toDateString();
            $dayLogs = $logs->get($date, collect());

            // First in and last out, not first and last row: there are four
            // punch types and a break is neither (trap 6).
            $firstIn    = $dayLogs->firstWhere('type', 'in');
            $lastOut    = $dayLogs->last(fn (AttendanceLog $log) => $log->type === 'out');
            // The FIRST start and the LAST end, so on a day with several breaks
            // the pair is the envelope round all of them and not one break.
            // `break_count` is what tells the two apart: 11:00-13:45 spanning
            // 2h45m while `break_minutes` says 60 is not broken arithmetic, it
            // is three breaks, and a reader cannot know that from the times
            // alone. Same reasoning as the punch count beside in and out.
            $breakStart = $dayLogs->firstWhere('type', 'break_start');
            $breakEnd   = $dayLogs->last(fn (AttendanceLog $log) => $log->type === 'break_end');
            $breakCount = $dayLogs->where('type', 'break_start')->count();

            $shift = $employee->shiftOn($date);

            $status = $this->dayStatus(
                $dayLogs->isNotEmpty(),
                isset($onLeave[$date]),
                isset($holidays[$date]),
                $daysOff->has($date),
                isset($working[$date]),
            );

            // Absence is a verdict on a day that is over. Until the shift ends
            // the employee may still turn up, and "absent" on this morning's
            // row also cost them their score for it — the same reason
            // onTimeStreak() skips today. A day with no shift runs to midnight.
            if ($status === 'absent' && ! $this->dayIsOver($employee, $date)) {
                $status = 'not_yet';
            }

            $rows->push([
                'date'    => $date,
                'weekday' => $day->format('D'),
                'status'  => $status,
                'late'           => $firstIn?->status === 'late',
                'early_leave'    => $lastOut?->status === 'early_leave',
                'first_in'       => $firstIn?->scanned_at,
                'last_out'       => $lastOut?->scanned_at,
                'break_start'    => $breakStart?->scanned_at,
                'break_end'      => $breakEnd?->scanned_at,
                'break_count'    => $breakCount,
                'break_minutes'  => $this->punchedBreakMinutes($dayLogs),
                'worked_minutes' => $this->workedMinutes($dayLogs, null, $shift),
                'punches'        => $dayLogs->count(),
                'holiday'        => $holidays[$date] ?? null,
                'shift'          => $shift,
                'remarks'        => $dayLogs->pluck('notes')->filter()->first(),
            ]);
        }

        return $rows;
    }

    /**
     * Prevent accidental duplicate scans within a short cooldown.
     *
     * Compares against created_at (always stored/read in UTC) rather than
     * scanned_at — scanned_at is written in the company timezone, so comparing
     * it to now() would mismatch by the tz offset and skip the guard entirely.
     */
    public function recentlyScanned(Employee $employee, int $cooldownSeconds = 60): bool
    {
        $last = AttendanceLog::where('employee_id', $employee->id)
            ->orderByDesc('created_at')
            ->first();

        return $last && $last->created_at->diffInSeconds(now()) < $cooldownSeconds;
    }

    /**
     * The day a punch is counted against.
     *
     * Normally today. On a shift that crosses midnight it is the day the shift
     * started, so a 22:00 clock-in and the 06:00 clock-out that ends the same
     * stretch of work share a work_date instead of being split across two — a
     * split that would break in/out pairing and leave the night worker looking
     * absent on one day and half-present on the next.
     *
     * Public because the screens have to agree with the record: a night worker
     * opening the app at 02:00 must be shown the day their punch would land on,
     * not the calendar date on their phone.
     */
    public function workDateFor(Employee $employee, Carbon $now): string
    {
        if ($now->hour >= Shift::NIGHT_CUTOFF_HOUR) {
            return $now->toDateString();
        }

        // Before noon, the question is whether *yesterday's* shift was still
        // running — which is yesterday's roster entry, not today's. On a
        // rotation the two are routinely different shifts.
        $yesterday = $now->copy()->subDay()->toDateString();
        $shift = $employee->shiftOn($yesterday);

        return $shift && $shift->crossesMidnight() ? $yesterday : $now->toDateString();
    }

    /**
     * Hand a punch to the company's conditional rules (A2.9).
     *
     * Called after the row is written, never before: a rule reads what was
     * recorded, and a rule that ran first could describe a punch that then
     * failed to save. The engine already swallows everything, and this catch is
     * the second one on purpose — the cost of a mistake here is an employee who
     * cannot clock in, so it is worth being wrong twice in the safe direction.
     *
     * `summary` is the sentence the notification carries. Built here rather
     * than in the engine because this is the layer that knows a punch from a
     * leave request; the engine only knows it was handed a sentence.
     */
    protected function runPunchRules(Employee $employee, AttendanceLog $log, Carbon $at): void
    {
        try {
            $this->rules->fire(
                trigger: PolicyRule::TRIGGER_PUNCH,
                companyId: $employee->company_id,
                employee: $employee,
                context: [
                    'status'        => $log->status,
                    'type'          => $log->type,
                    'source'        => $log->source,
                    'office_id'     => $log->office_id,
                    'department_id' => $employee->department_id,
                    'minutes_late'  => $this->lateMinutes($employee, $at, $log->work_date?->toDateString()),
                    'summary'       => sprintf(
                        '%s clocked %s at %s and was recorded as %s.',
                        $employee->full_name,
                        $log->type === 'in' ? 'in' : 'out',
                        $at->format('H:i'),
                        str_replace('_', ' ', (string) $log->status),
                    ),
                ],
                subject: $log,
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * How many minutes past the grace window an arrival was, or zero.
     *
     * Zero for a punch that was not late and for every clock-out, so a rule
     * asking `minutes_late at_least 20` cannot match somebody leaving. It reads
     * the same start `determineStatus` does — through `graceStart()`, which is
     * why that is a method rather than four lines inlined in one place: two
     * copies of this arithmetic would drift the first time a shift gained a
     * setting, and the pair of them are what decides whether somebody is marked
     * late and by how much.
     */
    public function lateMinutes(Employee $employee, Carbon $at, ?string $workDate = null): int
    {
        $start = $this->graceStart($employee, $at, $workDate);

        return $at->greaterThan($start) ? (int) $start->diffInMinutes($at) : 0;
    }

    /**
     * The moment an arrival stops being on time: shift start plus its grace.
     *
     * Shared by `determineStatus` and `lateMinutes` so the boundary and the
     * distance past it can never disagree.
     */
    protected function graceStart(Employee $employee, Carbon $now, ?string $workDate = null): Carbon
    {
        $shift = $employee->shiftOn($workDate ?? $now->toDateString());
        $company = $employee->company;

        $startTime = $shift->start_time ?? $this->dayPolicy($company, 'default_day_start');
        $grace = (int) ($shift->late_grace_minutes ?? $this->dayPolicy($company, 'default_day_grace_minutes'));

        $start = Carbon::parse($now->toDateString() . ' ' . $startTime, $now->timezone)
            ->addMinutes($grace);

        // Arriving after midnight for a shift that began last night: the start
        // to measure against is yesterday's, not tonight's.
        if (($shift?->crossesMidnight() ?? false) && $now->hour < Shift::NIGHT_CUTOFF_HOUR) {
            $start->subDay();
        }

        return $start;
    }

    /**
     * A default-day value, for a punch with no shift behind it.
     *
     * Null-safe on the company because an employee row can outlive the company
     * being loaded — `$employee->company` is a relation, not a guarantee — and
     * a punch must still be judged rather than fatal. The constant is the same
     * value the column would have answered, so the two paths cannot drift.
     */
    protected function dayPolicy(?Company $company, string $key): string|int
    {
        return $company?->policy($key) ?? Company::POLICY_DEFAULTS[$key];
    }

    /**
     * Status is measured against the shift the employee actually works — their
     * own if one is set for them, otherwise their department's. On a clock-in,
     * compare to shift start (+ grace) for lateness; on a clock-out, compare to
     * shift end for early leave.
     *
     * When no shift applies at all the company's own default day is used —
     * `default_day_start`, `default_day_end` and `default_day_grace_minutes`,
     * which ship as 09:00–17:00 / 15 and are editable on the Policies screen.
     */
    protected function determineStatus(string $type, Carbon $now, Employee $employee, ?string $workDate = null): string
    {
        // The shift rostered for the day this punch counts against — not
        // whatever the employee's standing shift happens to be.
        $shift = $employee->shiftOn($workDate ?? $now->toDateString());

        // No shift for this day: an unplanned day, or a rostered day off that
        // somebody worked anyway. The company says what an ordinary day looks
        // like — these were literals until 2026-09-21, which made them the one
        // rule in this service that no client could correct. The start and its
        // grace are read inside graceStart(); only the end is needed here.
        $endTime   = $shift->end_time ?? $this->dayPolicy($employee->company, 'default_day_end');
        $overnight = $shift?->crossesMidnight() ?? false;
        $small     = $now->hour < Shift::NIGHT_CUTOFF_HOUR;

        if ($type === 'in') {
            // Shift start plus its grace, overnight included — shared with
            // lateMinutes() so the boundary and the distance past it agree.
            return $now->greaterThan($this->graceStart($employee, $now, $workDate)) ? 'late' : 'ontime';
        }

        // type === 'out'
        $end = Carbon::parse($now->toDateString() . ' ' . $endTime, $now->timezone);

        // Leaving before midnight on a night shift: the end that matters is
        // tomorrow morning's, so anything now is early.
        if ($overnight && ! $small) {
            $end->addDay();
        }

        return $now->lessThan($end) ? 'early_leave' : 'ontime';
    }

    /**
     * Read a stored scan time as the wall clock it actually is.
     *
     * scanned_at is written in the company's timezone but read back as if it
     * were the app's, so the value is a wall-clock reading with the wrong zone
     * bolted on. Anything that compares it to a real instant, or hands it to a
     * client that will convert it, has to restate it first:
     *
     *   wallClock($log->scanned_at, $company->tz())  → the true instant, for display
     *   wallClock(now($company->tz()))               → "now" in the stored frame, for maths
     *
     * Without this a punch made one second ago in New York looks four hours
     * old. recentlyScanned() sidesteps the same trap by comparing created_at,
     * which is genuinely UTC.
     */
    public function wallClock(Carbon $moment, ?string $timezone = null): Carbon
    {
        return Carbon::parse($moment->format('Y-m-d H:i:s'), $timezone ?? config('app.timezone'));
    }

    /**
     * Minutes worked across a day's punches.
     *
     * Pairs each "in" with the "out" that follows it. Logs must already be in
     * chronological order — this walks them once rather than sorting, because
     * every caller is reading them back out of an ordered query anyway.
     *
     * A stretch still open at the end of the list only counts when $openUntil is
     * given: on today that is "worked so far", but on a past day where somebody
     * forgot to clock out there is no honest number to report, so it counts as
     * nothing rather than as a guess.
     *
     * @param  iterable<int, AttendanceLog>  $logs
     */
    public function workedMinutes(
        iterable $logs,
        ?Carbon $openUntil = null,
        ?Shift $shift = null,
    ): int {
        $logs = collect($logs);

        $present = $this->presentMinutes($logs, $openUntil);
        $punched = $this->punchedBreakMinutes($logs, $openUntil);

        // Without a shift there is no policy to read, so the break comes off as
        // taken — which is what every caller got before A5.7 and what a shift
        // with the default policy still gets.
        return (int) max(0, $present - ($shift
            ? $shift->actualBreakDeduction($punched)
            : $punched));
    }

    /**
     * Minutes between checking in and checking out, breaks ignored.
     *
     * Present time rather than paid time: what comes off it for breaks is the
     * shift's business (A5.7), and computing the two together is what made the
     * policy impossible to express.
     *
     * @param  iterable<int, AttendanceLog>  $logs
     */
    public function presentMinutes(iterable $logs, ?Carbon $openUntil = null): int
    {
        $minutes = 0;
        $openedAt = null;

        foreach ($logs as $log) {
            // Breaks (A4.15) sit inside the stretch rather than closing it:
            // somebody on their lunch has not clocked out, and treating it as a
            // check-out would make the afternoon look like a second attendance
            // for the day.
            if ($log->type === 'break_start' || $log->type === 'break_end') {
                continue;
            }

            if ($log->type === 'in') {
                // Two "in"s in a row: the first one is the stretch that is still
                // running, so the later one is ignored rather than restarting it.
                $openedAt ??= $log->scanned_at;
                continue;
            }

            if ($openedAt) {
                $minutes += max(0, $openedAt->diffInMinutes($log->scanned_at));
                $openedAt = null;
            }
        }

        if ($openedAt && $openUntil) {
            $minutes += max(0, $openedAt->diffInMinutes($openUntil));
        }

        return (int) max(0, $minutes);
    }

    /**
     * How long the breaks somebody actually punched lasted.
     *
     * @param  iterable<int, AttendanceLog>  $logs
     */
    public function punchedBreakMinutes(iterable $logs, ?Carbon $openUntil = null): int
    {
        $minutes = 0;
        $openedAt = null;
        $breakStartedAt = null;

        foreach ($logs as $log) {
            if ($log->type === 'break_start') {
                // Two starts in a row: the first is the break that is running.
                $breakStartedAt ??= $log->scanned_at;
                continue;
            }

            if ($log->type === 'break_end') {
                if ($breakStartedAt) {
                    $minutes += max(0, $breakStartedAt->diffInMinutes($log->scanned_at));
                    $breakStartedAt = null;
                }
                continue;
            }

            if ($log->type === 'in') {
                $openedAt ??= $log->scanned_at;
                continue;
            }

            if ($openedAt) {
                $openedAt = null;

                // A break left open when the day was closed out is discarded
                // rather than run to the check-out: its length is unknown, and
                // guessing it long would silently cut somebody's hours.
                $breakStartedAt = null;
            }
        }

        // Still on a break right now — count what has elapsed, so "worked
        // today" does not tick upward while somebody is at lunch.
        if ($openedAt && $openUntil && $breakStartedAt) {
            $minutes += max(0, $breakStartedAt->diffInMinutes($openUntil));
        }

        return (int) max(0, $minutes);
    }

    /**
     * The days whose **first** check-in was late, as `employeeId|date` keys.
     *
     * Lateness is a property of the day, not of every punch in it. Somebody who
     * clocks in late, steps out and comes back has one late morning and three
     * `in` rows, and counting the rows reports three black marks against one
     * present day — a number that cannot be reconciled with the present-days
     * column beside it, and that reaches a payroll export.
     *
     * The **first** punch decides, not any of them. `status` is computed per
     * punch against the shift start, so an afternoon return is stamped `late`
     * as a matter of arithmetic; it is not a late arrival, and only the arrival
     * is one.
     *
     * Keyed by employee as well as date so a single collection can carry a
     * whole company's week — the same key the present-days count uses, which is
     * what keeps the two columns answering the same question.
     *
     * @param  iterable<int, AttendanceLog>  $logs
     * @return Collection<int, string>
     */
    public function lateDayKeys(iterable $logs): Collection
    {
        return collect($logs)
            ->filter(fn (AttendanceLog $log) => $log->type === 'in')
            ->groupBy(fn (AttendanceLog $log) => $log->employee_id . '|' . (
                $log->work_date instanceof Carbon
                    ? $log->work_date->toDateString()
                    : (string) $log->work_date
            ))
            ->map(fn (Collection $day) => $day->sortBy('scanned_at')->first())
            ->filter(fn (?AttendanceLog $first) => $first?->status === 'late')
            ->keys();
    }

    /** Whether a day's punches include a completed break. */
    public function hasBreakPunches(iterable $logs): bool
    {
        foreach ($logs as $log) {
            if ($log->type === 'break_end') {
                return true;
            }
        }

        return false;
    }

    /**
     * How long the employee was scheduled to work on a date, in minutes.
     *
     * End minus start, less the unpaid break. Null when nobody was rostered —
     * a day off has no schedule to measure against, and returning 0 instead
     * would make "not expected in" indistinguishable from "expected in for no
     * time at all", which is the distinction overtime turns on.
     */
    public function scheduledMinutesFor(Employee $employee, string $workDate): ?int
    {
        $shift = $employee->shiftOn($workDate);

        if (! $shift) {
            return null;
        }

        // Both sides parsed the same way, deliberately: this is a duration, and
        // a zone that applies to one end and not the other would make an
        // eight-hour shift come out four hours long.
        $start = Carbon::parse($workDate . ' ' . $shift->start_time);
        $end   = Carbon::parse($workDate . ' ' . $shift->end_time);

        // A shift ending before it starts runs past midnight.
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        // A **paid** break (A5.7) stays in the scheduled figure, because it
        // stays in the worked one. Taking it out of only one of the two would
        // put them on different footings and manufacture a break's worth of
        // overtime on every such shift, every day.
        // The short-day floor is read here for that same reason: a shift too
        // short to owe a break must not have one taken out of its scheduled
        // figure while the worked figure keeps it.
        $span = (int) $start->diffInMinutes($end);

        return max(0, $span - $shift->scheduledBreakDeduction($span));
    }

    /**
     * Overtime for one employee on one day (A4.14).
     *
     * Worked time beyond what the day was scheduled for. Four cases, and the
     * awkward ones are the point:
     *
     * - Rostered day, worked past the end: the excess, less a threshold, so
     *   packing up two minutes late does not earn overtime every day.
     * - Unrostered day: every minute is beyond schedule, so all of it counts.
     * - Forgot to check out: workedMinutes reports 0 for a stretch left open on
     *   a past day rather than guessing, so overtime is 0 too. Silence beats an
     *   invented number that ends up in a payroll export.
     * - Implausible day: capped, because one bad punch closed by a later manual
     *   entry should not become a 14-hour claim.
     *
     * @param  iterable<int, AttendanceLog>  $logs  the day's punches, in order
     * @return array{worked: int, scheduled: int|null, overtime: int, rostered: bool, capped: bool}
     *         `worked` is paid time — present time with the unpaid break already
     *         taken out — so that it and `scheduled` are on the same footing and
     *         the difference between them is the overtime.
     */
    public function overtimeFor(Employee $employee, string $workDate, iterable $logs): array
    {
        $logs      = collect($logs);
        $scheduled = $this->scheduledMinutesFor($employee, $workDate);
        $rostered  = $scheduled !== null;

        $shift   = $employee->shiftOn($workDate);
        $present = $this->presentMinutes($logs);
        $punched = $this->punchedBreakMinutes($logs);

        // Compare like with like. `scheduled` already excludes the unpaid
        // break, so `worked` has to as well — and what "the unpaid break" means
        // is the shift's to say (A5.7), read in exactly one place.
        //
        // No shift is the same fact as not rostered — `scheduledMinutesFor`
        // returns null exactly when `shiftOn` does — and it is the one case
        // with no policy to read, so the break comes off as taken.
        $worked = $shift === null
            ? max(0, $present - $punched)
            : max(
                0,
                $present - $shift->settledBreakDeduction(
                    $punched,
                    $this->hasBreakPunches($logs),
                    // The day's own length, so a day too short to owe a break
                    // is not charged for one (A5.7).
                    $present,
                ),
            );

        $threshold = (int) config('attendance.overtime.threshold_minutes', 15);
        $cap       = config('attendance.overtime.daily_cap_minutes');

        if (! $rostered) {
            $overtime = config('attendance.overtime.count_unrostered_days', true) ? $worked : 0;
        } else {
            $over = $worked - $scheduled;
            // The threshold decides whether it counts, not how much: once the
            // day is genuinely long, the whole excess is owed. Subtracting the
            // threshold as well would quietly short every claim by 15 minutes.
            $overtime = $over > $threshold ? $over : 0;
        }

        $capped = false;

        if ($cap !== null && $overtime > (int) $cap) {
            $overtime = (int) $cap;
            $capped = true;
        }

        return [
            'worked'    => $worked,
            'scheduled' => $scheduled,
            'overtime'  => max(0, $overtime),
            'rostered'  => $rostered,
            'capped'    => $capped,
        ];
    }

    /**
     * The moment an employee's shift began on a given work date.
     *
     * Always on the work date itself — a shift that crosses midnight is still
     * named for the day it started, which is what makes `shiftEndFor()` the
     * asymmetric one. Null when nobody is rostered.
     */
    public function shiftStartFor(Employee $employee, string $workDate): ?Carbon
    {
        $shift = $employee->shiftOn($workDate);

        return $shift
            ? Carbon::parse($workDate . ' ' . $shift->start_time, $this->tzFor($employee))
            : null;
    }

    /**
     * The timezone a roster time is written in.
     *
     * A shift stores `09:00:00` and means nine in the morning where the company
     * is. Parsing that without a zone gives nine o'clock UTC, and every caller
     * here compares the result against `now($company->tz())` — an instant. For a
     * company on UTC the two agree and nothing was ever wrong; for one four
     * hours behind, "has the shift ended?" was answering yes four hours early,
     * which auto-closed a day people were still working.
     */
    protected function tzFor(Employee $employee): string
    {
        return $employee->company?->tz() ?? config('app.timezone');
    }

    /**
     * The moment an employee's shift ended on a given work date.
     *
     * On a shift that crosses midnight this is the following morning, which is
     * the whole reason it is computed here rather than pasted together from a
     * date and a time at each call site. Null when nobody is rostered — a day
     * off has no end to measure against.
     */
    public function shiftEndFor(Employee $employee, string $workDate): ?Carbon
    {
        $shift = $employee->shiftOn($workDate);

        if (! $shift) {
            return null;
        }

        $end = Carbon::parse($workDate . ' ' . $shift->end_time, $this->tzFor($employee));

        return $shift->crossesMidnight() ? $end->addDay() : $end;
    }

    /**
     * Whether a work date has finished — its shift has ended, or, with no
     * shift to measure against, the day itself has, in the company's zone.
     */
    public function dayIsOver(Employee $employee, string $workDate): bool
    {
        $end = $this->shiftEndFor($employee, $workDate)
            ?? Carbon::parse($workDate, $this->tzFor($employee))->endOfDay();

        return Carbon::now()->gte($end);
    }

    /**
     * Days where somebody clocked in and never clocked out.
     *
     * Keyed by employee so a caller can act per person. Only the most recent
     * punch matters: an in/out/in sequence is still open, and an in/out one is
     * not, regardless of how many pairs came before.
     *
     * @return \Illuminate\Support\Collection<int, AttendanceLog>
     */
    public function openPunches(int $companyId, string $workDate): \Illuminate\Support\Collection
    {
        return AttendanceLog::with('employee')
            ->where('company_id', $companyId)
            ->whereDate('work_date', $workDate)
            ->orderBy('scanned_at')
            ->get()
            ->groupBy('employee_id')
            ->map(fn ($logs) => $logs->last())
            ->filter(fn (AttendanceLog $last) => $last->type === 'in');
    }

    /**
     * Who is on the clock at this moment (A4.19).
     *
     * Three buckets, because "who is in" has three honest answers and a board
     * that shows only the first is the one people stop trusting:
     *
     *  - `in`      — clocked in, not yet out. Includes people on a break, with
     *                the break flagged, because they are still at work.
     *  - `left`    — clocked in and back out again. They were here today.
     *  - `not_in`  — no punch at all, and no approved leave. This is the bucket
     *                somebody is actually looking for.
     *
     * Approved leave is reported separately and never as "not in": the board is
     * read to find out who is unaccounted for, and somebody on booked holiday is
     * accounted for.
     *
     * Yesterday's date is considered as well as today's, because a night shift
     * that began yesterday is still yesterday's work date at two in the morning
     * and the person is very much at work.
     *
     * @return array{in: array, left: array, not_in: array, on_leave: array, as_of: \Carbon\Carbon}
     */
    public function whoIsIn(int $companyId, ?int $officeId = null, ?array $officeIds = null): array
    {
        $company = \App\Models\Company::find($companyId);
        $now = Carbon::now($company?->tz() ?? config('app.timezone'));

        $employees = Employee::with(['department', 'office'])
            ->where('company_id', $companyId)->active()
            ->when($officeId, fn ($q) => $q->where('office_id', $officeId))
            // SaaS 4b: a branch-limited HR user's board shows their branches.
            ->when($officeIds !== null, fn ($q) => $q->whereIn('office_id', $officeIds))
            ->orderBy('first_name')
            ->get();

        // forDates rather than whereIn on the two dates: work_date carries a
        // time component on any engine without a real DATE type, so a string
        // match against "2026-08-05" finds nothing.
        $punches = AttendanceLog::whereIn('employee_id', $employees->pluck('id'))
            ->forDates($now->copy()->subDay()->toDateString(), $now->toDateString())
            ->orderBy('scanned_at')
            ->get()
            ->groupBy('employee_id');

        $onLeave = $this->leave->onLeaveOn($companyId, $now->toDateString());

        $buckets = ['in' => [], 'left' => [], 'not_in' => [], 'on_leave' => []];

        foreach ($employees as $employee) {
            $logs = $punches->get($employee->id, collect());
            $last = $logs->last();

            if ($last && in_array($last->type, ['in', 'break_start', 'break_end'], true)) {
                $buckets['in'][] = [
                    'employee'  => $employee,
                    'since'     => $logs->firstWhere('type', 'in')?->scanned_at,
                    'on_break'  => $last->type === 'break_start',
                    'last'      => $last,
                ];

                continue;
            }

            if ($last && $last->type === 'out') {
                $buckets['left'][] = [
                    'employee' => $employee,
                    'since'    => $logs->firstWhere('type', 'in')?->scanned_at,
                    'until'    => $last->scanned_at,
                ];

                continue;
            }

            // No punch at all. Booked leave explains it; nothing else does.
            if ($onLeave->has($employee->id)) {
                $buckets['on_leave'][] = [
                    'employee' => $employee,
                    'leave'    => $onLeave->get($employee->id),
                ];

                continue;
            }

            $buckets['not_in'][] = ['employee' => $employee];
        }

        $buckets['as_of'] = $now;

        return $buckets;
    }

    /**
     * Aggregate summary tiles for a date (company-wide or per office).
     *
     * Approved leave is not absence. Somebody who booked the day off and did not
     * clock in is reported as on leave; only the remainder — nobody knows where
     * they are — counts as absent.
     *
     * `$officeIds` limits every count to those branches (SaaS 4b, a
     * branch-limited HR user); null is the whole company.
     *
     * @return array{present:int,late:int,on_leave:int,absent:int,total:int}
     */
    public function daySummary(int $companyId, ?string $date = null, ?array $officeIds = null): array
    {
        // The company's today, not the server's: from 8pm Eastern a UTC today
        // is tomorrow, and the tiles read zero until midnight.
        $date ??= Company::localNowFor($companyId)->toDateString();

        $inBranch = fn ($q) => $q->when($officeIds !== null, fn ($w) => $w->whereIn('office_id', $officeIds));

        $totalEmployees = Employee::where('company_id', $companyId)->active()->tap($inBranch)->count();

        $rows = AttendanceLog::query()
            ->select('employee_id', DB::raw("MIN(CASE WHEN type='in' THEN status END) as in_status"))
            ->whereHas('employee', fn ($q) => $inBranch($q->where('company_id', $companyId)))
            ->whereDate('work_date', $date)
            ->where('type', 'in')
            ->groupBy('employee_id')
            ->get();

        $present = $rows->count();
        $late = $rows->where('in_status', 'late')->count();

        // Anyone who turned up despite booking the day off is counted present,
        // not on leave — otherwise the three tiles would sum past the headcount.
        $onLeaveIds = $this->leave->onLeaveOn($companyId, $date)->keys();

        if ($officeIds !== null) {
            $onLeaveIds = $onLeaveIds->intersect(
                Employee::whereIn('id', $onLeaveIds)->whereIn('office_id', $officeIds)->pluck('id'),
            );
        }

        $onLeave = $onLeaveIds
            ->diff($rows->pluck('employee_id'))
            ->count();

        $absent = max(0, $totalEmployees - $present - $onLeave);

        return [
            'present'  => $present,
            'late'     => $late,
            'on_leave' => $onLeave,
            'absent'   => $absent,
            'total'    => $totalEmployees,
        ];
    }

    /**
     * Close a day somebody clocked into and never out of.
     *
     * Writes a real "out" punch at the shift's scheduled end, marked
     * `source: auto` with a note saying so. Two alternatives were worse:
     * leaving it open reports zero hours for a day that was worked, and
     * stamping the current time would credit every hour since — somebody who
     * forgot on Friday would show as having worked the weekend.
     *
     * The row is deliberately indistinguishable from a real punch to every
     * report, and completely distinguishable to anyone looking at it: the
     * hours are the scheduled ones, and the source says nobody pressed a
     * button. HR corrects it from there.
     */
    public function autoClose(AttendanceLog $openPunch): ?AttendanceLog
    {
        $employee = $openPunch->employee;
        $workDate = $openPunch->work_date->toDateString();

        $end = $employee ? $this->shiftEndFor($employee, $workDate) : null;

        if (! $end) {
            return null;
        }

        // Someone who clocked in after their shift had already ended would
        // otherwise get an "out" before their "in".
        if ($end->lessThanOrEqualTo($openPunch->scanned_at)) {
            return null;
        }

        return AttendanceLog::create([
            'company_id'  => $openPunch->company_id,
            'employee_id' => $openPunch->employee_id,
            'office_id'   => $openPunch->office_id,
            'type'        => 'out',
            'scanned_at'  => $end,
            'work_date'   => $workDate,
            'status'      => 'ontime',
            'source'      => 'auto',
            'notes'       => 'Automatically closed at the scheduled shift end — no clock-out was recorded.',
        ]);
    }

    /**
     * Recompute and store a monthly attendance score for an employee.
     *
     * Absence is measured against the days the company actually works, and an
     * approved leave day is accounted for rather than counted against the
     * employee. Only a working day with no punch and no leave is an absence.
     */
    public function computeMonthlyScore(Employee $employee, string $period): void
    {
        [$year, $month] = explode('-', $period);

        $start = Carbon::create((int) $year, (int) $month, 1)->startOfMonth();
        $end   = $start->copy()->endOfMonth();

        $logs = AttendanceLog::where('employee_id', $employee->id)
            ->whereYear('work_date', $year)
            ->whereMonth('work_date', $month)
            ->where('type', 'in')
            ->get();

        $presentDates = $logs->pluck('work_date')
            ->map(fn ($d) => $d instanceof Carbon ? $d->toDateString() : (string) $d)
            ->unique();

        $presentDays = $presentDates->count();
        // Days, not punches — see lateDayKeys.
        $lateCount = $this->lateDayKeys($logs)->count();
        $ontime = max(0, $presentDays - $lateCount);
        $ontimePct = $presentDays > 0 ? round($ontime / $presentDays * 100, 2) : 0;

        $expected = count($this->leave->workingDatesBetween(
            $employee->company, $start->toDateString(), $end->toDateString(),
        ));

        $leaveDates = collect($this->leave->leaveDatesByEmployee(
            $employee->company_id, $start->toDateString(), $end->toDateString(),
        )[$employee->id] ?? []);

        // Union, not a subtraction of both counts: somebody who clocked in on a
        // day they had also booked off would otherwise be subtracted twice and
        // pull the absence count below what it should be.
        $covered = $presentDates->merge($leaveDates)->unique()->count();

        \App\Models\AttendanceScore::updateOrCreate(
            ['employee_id' => $employee->id, 'period' => $period, 'period_type' => 'monthly'],
            [
                'company_id'   => $employee->company_id,
                'present_days' => $presentDays,
                'late_count'   => $lateCount,
                'leave_days'   => $leaveDates->count(),
                'absent_count' => max(0, $expected - $covered),
                'ontime_pct'   => $ontimePct,
                'score'        => $this->scorePercent(
                    ontimeDays: max(0, $presentDays - $lateCount),
                    obligedDays: max(0, $expected - $leaveDates->count()),
                ) ?? 0,
            ]
        );
    }

    /**
     * The attendance score, as a whole percentage (B3.5).
     *
     * One sentence: **of the days you were meant to be here, how many did you
     * make on time?** Approved leave is neither credit nor penalty — it comes
     * out of the denominator, because a booked day off is not a day you failed
     * to attend.
     *
     * `null`, never zero, when nothing was expected. A month spent entirely on
     * leave, or a week with no working days in it, has no score; showing 0 for
     * that would read as a failure and would be the worst possible thing to put
     * in front of somebody on their first day back.
     *
     * The arithmetic lives here so the monthly row and the API answer cannot
     * drift into meaning different things by the same name.
     */
    public function scorePercent(int $ontimeDays, int $obligedDays): ?int
    {
        if ($obligedDays <= 0) {
            return null;
        }

        // Clamped: a day worked while on approved leave counts as attendance
        // but was never in the denominator, so the ratio can exceed 1.
        return (int) min(100, round($ontimeDays / $obligedDays * 100));
    }

    /**
     * The score for a window, read off the same day rows the caller is showing.
     *
     * Deliberately computed from the rows rather than from a second pass over
     * the calendar. The number sits directly above the list it summarises, and
     * a score that disagreed with the days printed under it would be worse than
     * no score at all — so it is the same data or nothing.
     *
     * A day counts as "meant to be here" when its status is `present` or
     * `absent`; `leave`, `holiday`, `weekend` and `day_off` are all days nobody
     * expected. See dayStatus() for why turning up beats every reason not to.
     *
     * @param  iterable<array{status: string, late: bool}>  $days
     * @return array{score: int|null, ontime_days: int, obliged_days: int}
     */
    public function scoreFromDays(iterable $days): array
    {
        $obliged = 0;
        $ontime  = 0;

        foreach ($days as $day) {
            if (! in_array($day['status'] ?? null, ['present', 'absent'], true)) {
                continue;
            }

            $obliged++;

            if ($day['status'] === 'present' && ! ($day['late'] ?? false)) {
                $ontime++;
            }
        }

        return [
            'score'        => $this->scorePercent($ontime, $obliged),
            'ontime_days'  => $ontime,
            'obliged_days' => $obliged,
        ];
    }

    /** How far back a streak is counted before it is simply called long. */
    public const STREAK_MAX_DAYS = 366;

    /**
     * Consecutive days arrived on time, counting backwards from today (B3.5).
     *
     * **Not a property of the window on screen.** The history screen offers 7,
     * 30 and 92 days and the score follows whichever is chosen; a streak does
     * not — "eleven days" means eleven days, and a number that reset when
     * somebody changed a dropdown would be nonsense.
     *
     * Three rules, and the third is the one that makes it usable:
     *
     *  - A day nobody expected — weekend, holiday, approved leave, rostered
     *    day off — neither breaks the streak nor extends it. A week's holiday
     *    should not cost somebody their record.
     *  - A day they were expected and were absent, or arrived late, ends it.
     *  - **Today is only ever counted, never held against them.** Ask at nine
     *    in the morning before anybody has clocked in and the honest answer is
     *    still yesterday's streak; treating an unfinished day as an absence
     *    would show every employee a zero every morning.
     */
    public function onTimeStreak(Employee $employee, ?string $asOf = null): int
    {
        $tz    = $this->tzFor($employee);
        $today = $asOf ?: Carbon::now($tz)->toDateString();
        $from  = Carbon::parse($today)->subDays(self::STREAK_MAX_DAYS)->toDateString();

        // Everything for the whole window in three queries rather than three
        // per day walked.
        $firstIn = AttendanceLog::where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $today)
            ->where('type', 'in')
            ->orderBy('scanned_at')
            ->get()
            ->groupBy(fn (AttendanceLog $log) => $log->work_date->toDateString())
            ->map(fn ($logs) => $logs->first());

        $working = array_flip($this->leave->workingDatesBetween($employee->company, $from, $today));
        $onLeave = array_flip($this->leave->leaveDatesByEmployee($employee->company_id, $from, $today)[$employee->id] ?? []);

        $daysOff = $employee->shiftAssignments()
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $today)
            ->where('is_day_off', true)
            ->pluck('date')
            ->map(fn ($d) => $d instanceof Carbon ? $d->toDateString() : (string) $d)
            ->flip();

        $streak = 0;

        for ($day = Carbon::parse($today); $day->toDateString() >= $from; $day->subDay()) {
            $date = $day->toDateString();
            $punch = $firstIn->get($date);

            // Turning up beats every reason not to, the same way dayStatus()
            // reads it: somebody who came in on their day off was on time.
            if ($punch) {
                if ($punch->status === 'late') {
                    break;
                }

                $streak++;
                continue;
            }

            // Nobody expected them. Neither breaks it nor extends it.
            if (! isset($working[$date]) || isset($onLeave[$date]) || $daysOff->has($date)) {
                continue;
            }

            // Expected, and no punch. The day is over, so it is an absence —
            // unless it is today, which is not over yet.
            if ($date === $today) {
                continue;
            }

            break;
        }

        return $streak;
    }
}
