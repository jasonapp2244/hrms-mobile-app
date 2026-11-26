<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use App\Notifications\Messages\PushMessage;
use App\Support\AppRoute;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Somebody on your team has asked for time off.
 *
 * Goes to whoever the request is waiting on — the line manager, or everyone who
 * can decide once it has reached HR.
 */
class LeaveRequestSubmitted extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * If the request is gone by the time a worker picks this up, say nothing.
     *
     * A queued notification stores the model as an id and reloads it on the way
     * out. Without this, a request withdrawn or removed in the meantime makes the
     * job throw ModelNotFoundException and fail for good, filling failed_jobs with
     * entries that read like a broken mail pipeline when nothing is broken. The
     * notification is about the request; no request, nothing worth sending.
     */
    public $deleteWhenMissingModels = true;

    /** A mail server that is briefly unreachable should not lose the message. */
    public $tries = 3;

    public function __construct(
        public LeaveRequest $leaveRequest,
    ) {}

    public function via(object $notifiable): array
    {
        return array_values(array_filter([
            'database',
            'mail',
            // Only when push is actually configured. Listing the channel on an
            // install with no credentials would queue work per notification
            // that can never do anything.
            config('fcm.enabled') ? 'fcm' : null,
        ]));
    }

    /**
     * The lock-screen version.
     *
     * Names the person and the dates and stops. A manager glancing at a phone
     * needs to know a decision is waiting and whose it is; the reason, the
     * clashes and the buttons are one tap away in the app.
     */
    public function toPush(object $notifiable): PushMessage
    {
        $request = $this->leaveRequest;

        return new PushMessage(
            title: __('notifications.leave_submitted.title', [
                'name' => $request->employee?->full_name,
            ]),
            body: __('notifications.leave_submitted.push', [
                'type' => $request->leaveType?->name,
                'from' => $request->start_date->translatedFormat('j M'),
                'to'   => $request->end_date->translatedFormat('j M'),
            ]),
            data: [
                'type'             => 'leave.submitted',
                'leave_request_id' => $request->id,
                // Tells the app which screen to open when it is tapped.
                'route' => AppRoute::forType('leave.submitted'),
            ],
        );
    }

    /**
     * The bell is written straight away; only the email waits for a worker.
     *
     * Queueing both would mean the notification count does not move until
     * somebody runs `queue:work`, which on a site without a worker configured
     * looks exactly like the feature not working. Writing one row is cheap
     * enough to do in the request; talking to a mail server is not.
     */
    public function viaConnections(): array
    {
        return [
            'database' => 'sync',
            'mail'     => config('queue.default'),
        ];
    }

    public function toDatabase(object $notifiable): array
    {
        $request = $this->leaveRequest;

        return [
            'type'         => 'leave.submitted',
            'title'        => __('notifications.leave_submitted.title', [
                'name' => $request->employee?->full_name,
            ]),
            'body'         => __('notifications.leave_submitted.body', [
                'days' => rtrim(rtrim(number_format((float) $request->days, 1), '0'), '.'),
                'type' => $request->leaveType?->name,
                'from' => $request->start_date->translatedFormat('M j'),
                'to'   => $request->end_date->translatedFormat('M j, Y'),
            ]),
            'leave_request_id' => $request->id,
            'employee_id'      => $request->employee_id,
            'employee'         => $request->employee?->full_name,
            'stage'            => $request->stage_label,
            // Where the bell should take someone who taps it. An inbox rather
            // than the record itself: the point of the message is that a
            // decision is waiting. Which inbox depends on who is reading.
            'url' => self::urlFor($notifiable),
        ];
    }

    /**
     * The inbox this reader decides from.
     *
     * HR and admin decide in the company-wide register at /leave; the line
     * manager in the portal inbox. Sending HR to the portal inbox was a 403 —
     * the route is the manager's, and HR hold manage-leave, not a team.
     * NotificationController reuses this so rows written before the fix land
     * in the right place too.
     */
    public static function urlFor(object $notifiable): string
    {
        return method_exists($notifiable, 'can') && $notifiable->can('manage-leave')
            ? route('leave.index', ['status' => 'pending'])
            : route('employee.approvals.index');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $request = $this->leaveRequest;

        return \App\Support\MailBrand::message($notifiable)
            ->subject(__('notifications.leave_submitted.subject', [
                'name' => $request->employee?->full_name,
            ]))
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line(__('notifications.leave_submitted.line', [
                'name' => $request->employee?->full_name,
                'days' => rtrim(rtrim(number_format((float) $request->days, 1), '0'), '.'),
                'type' => $request->leaveType?->name,
            ]))
            ->line(__('notifications.leave_submitted.dates', [
                'from' => $request->start_date->translatedFormat('D j M Y'),
                'to'   => $request->end_date->translatedFormat('D j M Y'),
            ]))
            ->when((bool) $request->reason, fn (MailMessage $mail) => $mail->line(
                __('notifications.leave_submitted.reason', ['reason' => $request->reason]),
            ))
            ->action(__('notifications.leave_submitted.action'), self::urlFor($notifiable))
            ->line(__('notifications.leave_submitted.why'));
    }
}
