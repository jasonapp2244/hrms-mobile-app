<?php

/*
|--------------------------------------------------------------------------
| Todo lo que el servidor envía a alguien (C1.18)
|--------------------------------------------------------------------------
|
| Se redactan en el idioma de quien las recibe, no en el de quien las provoca:
| RR. HH. aprueba un permiso en inglés y el empleado lo lee en español. La
| aplicación consulta `User::preferredLocale()`, que lee `users.locale`.
|
*/

return [

    // --- Permiso solicitado, para quien tenga que decidirlo ----------------
    'leave_submitted' => [
        'title'   => ':name ha solicitado un permiso',
        'push'    => ':type, del :from al :to.',
        'body'    => ':days día(s) de :type, del :from al :to.',
        'subject' => 'Solicitud de permiso de :name',
        'line'    => ':name ha solicitado :days día(s) de :type.',
        'dates'   => 'Fechas: del :from al :to.',
        'reason'  => 'Motivo: :reason',
        'action'  => 'Revisar la solicitud',
        'why'     => 'Recibes este mensaje porque la solicitud está pendiente de ti.',
    ],

    // --- Qué ha pasado con el permiso que pediste --------------------------
    'leave_decided' => [
        'title' => [
            'approved'         => 'Tu permiso ha sido aprobado',
            'rejected'         => 'Tu solicitud de permiso ha sido rechazada',
            'cancelled'        => 'Tu solicitud de permiso ha sido retirada',
            'manager_approved' => 'Tu solicitud de permiso ha pasado a RR. HH.',
            'default'          => 'Tu solicitud de permiso se ha actualizado',
        ],
        'body' => [
            'approved'         => 'Tu :type del :dates ha sido aprobado.',
            'rejected'         => 'Tu :type del :dates no ha sido aprobado.',
            'cancelled'        => 'Tu :type del :dates ha sido retirado.',
            'manager_approved' => 'Tu responsable ha aprobado :type del :dates. Ahora está en RR. HH. para la decisión final.',
            'default'          => 'Tu :type del :dates se ha actualizado.',
        ],
        'note'   => 'Nota: :note',
        'action' => 'Ver tus permisos',
        'range'  => ':from al :to',
    ],

    // --- Sigues fichado después de terminar el turno -----------------------
    // --- Tu turno está a punto de empezar (B5.1) --------------------------
    'shift_starting' => [
        'title' => 'Tu turno empieza pronto',
        'push'  => 'Empiezas a las :time. Toca para fichar la entrada.',
        'body'  => 'Tu turno empieza a las :time. Toca para fichar la entrada.',
    ],

    'missing_checkout' => [
        'title'  => 'Sigues con la entrada fichada',
        'push'   => 'Fichaste la entrada a las :time. Toca para fichar la salida.',
        'body'   => 'Fichaste la entrada a las :time y no se ha registrado ninguna salida. Toca para fichar la salida.',
        'line'   => 'Fichaste la entrada a las :time el :date y no se ha registrado ninguna salida.',
        'finish' => 'Si ya has terminado por hoy, ficha la salida.',
        'auto'   => 'Si no se registra nada, el día se cerrará automáticamente a la hora de fin de tu turno.',
        'action' => 'Fichar la salida',
    ],

    // --- El cuadrante publicado ha cambiado --------------------------------
    'schedule_updated' => [
        'changed' => 'Tu horario ha cambiado',
        'ready'   => 'Tu horario ya está disponible',
        'summary' => ':days día(s) entre el :from y el :to.',
        'action'  => 'Ver tu horario',
        'check'   => 'Revisa las horas antes de tu próximo turno: puede que hayan cambiado.',
    ],

    // --- Dirigidas a RR. HH., que trabajan en un escritorio -----------------
    'document_expiring' => [
        'title_expired'     => 'Documento caducado',
        'title_expiring'    => 'Documento a punto de caducar',
        'body'              => ':employee — :title (:type) :timing.',
        'subject_expired'   => 'Caducado: :title — :employee',
        'subject_expiring'  => 'Caduca pronto: :title — :employee',
        'greeting_expired'  => 'Un documento ha caducado',
        'greeting_expiring' => 'Un documento está a punto de caducar',
        'line'              => ':title (:type) de :employee :timing.',
        'action'            => 'Abrir sus documentos',
        'why'               => 'Recibes este mensaje porque gestionas las fichas de empleado.',
        'an_employee'       => 'Un empleado',
        'an_employee_lower' => 'un empleado',
        'employee_word'     => 'empleado',
        'timing' => [
            'none'          => 'no tiene fecha de caducidad',
            'expired_today' => 'caducó hoy',
            'expired_days'  => 'caducó hace :days día(s)',
            'expires_today' => 'caduca hoy',
            'expires_days'  => 'caduca en :days día(s)',
        ],
    ],

    'late_arrivals' => [
        'title'     => ':count llegada(s) tarde',
        'body_one'  => ':name fichó :minutes minuto(s) tarde.',
        'body_many' => ':count personas ficharon tarde el :date.',
        'subject'   => ':count llegada(s) tarde — :date',
        'greeting'  => 'Llegadas tarde del :date',
        'intro'     => 'Estos fichajes de entrada fueron posteriores al inicio del turno y fuera del margen de cortesía.',
        'row'       => '· :name (:department) — entrada a las :at, :minutes minuto(s) tarde',
        'action'    => 'Abrir el informe de llegadas tarde',
        'why'       => 'Recibes este mensaje porque tienes el permiso de informes.',
    ],

    // --- Restablecer la contraseña ------------------------------------------
    'password_reset' => [
        'subject'  => 'Restablece tu contraseña de :app',
        'greeting' => 'Hola :name:',
        'there'    => 'buenas',
        'line'     => 'Alguien ha pedido restablecer la contraseña de esta cuenta.',
        'action'   => 'Elegir una contraseña nueva',
        'expiry'   => 'Este enlace deja de funcionar en :minutes minutos y solo se puede usar una vez.',
        'ignore'   => 'Si no has sido tú, no ha cambiado nada: puedes ignorar este correo y tu contraseña seguirá igual.',
    ],

    // A4.21. El correo de bienvenida con el código de acceso de un solo uso.
    'employee_invite' => [
        'subject'         => 'Bienvenido a :app: inicia sesión en tu teléfono',
        'greeting'        => '¡Bienvenido, :name!',
        'intro'           => ':company usa :app para la asistencia y las ausencias. Empieza en tres pasos.',
        'step_install'    => 'Instala la app',
        'install_line'    => 'Instala :app en tu propio teléfono.',
        'step_scan'       => 'Inicia sesión con este código',
        'scan_line'       => 'Abre la app, pulsa «Iniciar sesión con QR» y apunta el teléfono a este código. Entrarás al momento.',
        'text_scan_line'  => 'Abre este correo en otra pantalla para ver el código de acceso; después abre la app, pulsa «Iniciar sesión con QR» y escanéalo.',
        'qr_alt'          => 'Tu código de acceso de un solo uso',
        'qr_rules'        => 'Este código funciona una vez, en un teléfono, durante :days días. Solo sirve para iniciar sesión: no permite fichar. No lo compartas.',
        'no_qr'           => 'Inicia sesión en la app con :email y la contraseña que te dio RR. HH.',
        'step_clock'      => 'Ficha en el trabajo',
        'clock_line'      => 'En la oficina, pulsa «Escanear para fichar» en la app y escanea el código de la pantalla. Vuelve a escanearlo al salir: la app sabe cuál es cuál.',
        'account_line'    => 'Tu correo de acceso es :email. Para elegir tu propia contraseña, usa',
        'password_link'   => 'He olvidado mi contraseña',
        'ignore'          => 'Si no esperabas este correo, puedes ignorarlo.',
    ],

    'greeting' => 'Hola :name:',

    // --- Un informe programado (A7.12) -------------------------------------
    'scheduled_report' => [
        'subject'      => ':title — del :from al :to',
        'your_company' => 'Tu empresa',
        'period'       => 'del **:from** al **:to**',
        'office'       => 'Oficina: :office',
        'figure'       => 'Dato',
        'value'        => 'Valor',
        'attached'     => 'El informe completo va adjunto como **:file**.',
        'action'       => 'Abrir en el panel',
        'why'          => 'Recibes este correo porque esta dirección está en la lista de un informe programado (:frequency). Un administrador puede cambiarlo o detenerlo en Informes → Informes programados.',
        'frequency'    => [
            'daily'   => 'cada día',
            'weekly'  => 'cada lunes',
            'monthly' => 'el día 1 de cada mes',
        ],
    ],


    // Alta autoservicio y correo de suscripción (SaaS).
    'signup_code' => [
        'subject'  => 'Tu código de alta en :app',
        'greeting' => 'Hola :name:',
        'line'     => 'Usa este código para terminar de crear :company en :app:',
        'expiry'   => 'El código caduca en :minutes minutos.',
        'ignore'   => 'Si no iniciaste un alta, puedes ignorar este correo.',
    ],
    'company_ready' => [
        'subject'  => ':company ya está lista en :app',
        'greeting' => 'Hola :name:',
        'line'     => 'Recibimos tu pago y :company está activa hasta el :date.',
        'panel'    => 'Abrir el panel web',
        'app'      => 'Tu personal instala la app :app e inicia sesión con el correo que les asignes.',
    ],
    'billing_reminder' => [
        'subject_renewal' => ':app se renueva el :date',
        'line_renewal'    => 'Tu suscripción anual de :app para :company se renueva automáticamente el :date.',
        'subject_unpaid'  => 'Termina de configurar :company en :app',
        'line_unpaid'     => 'Tu cuenta de :app para :company está pendiente de pago. Las altas sin pagar se eliminan a los :days días.',
        'action'          => 'Abrir facturación',
    ],

    'data_deletion' => [
        'subject' => 'Los datos de :company se eliminarán el :date',
        'line'    => 'La suscripción de :app para :company ha terminado. El :date se eliminarán para siempre todos sus registros: empleados, asistencia, ausencias y documentos.',
        'keep'    => 'Para conservarlos, descarga tus datos en la página de Facturación, o vuelve a suscribirte antes de esa fecha y todo seguirá igual.',
        'action'  => 'Abrir facturación',
    ],

    'billing_notice' => [
        'greeting' => 'Hola :name:',
        'amount'   => 'Importe pagado: :amount.',
        'invoice'  => 'Ver tu recibo',
        'app'      => 'También puedes gestionar la facturación desde la app :app: Perfil → Facturación.',
        'payment_received' => [
            'subject' => 'Pago recibido — :company está activa hasta el :date',
            'line'    => 'Gracias. Recibimos tu pago anual de :app y :company está activa hasta el :date.',
            'action'  => 'Ver facturación',
        ],
        'payment_failed' => [
            'subject' => 'Acción necesaria: falló tu pago de :app',
            'line'    => 'No pudimos cobrar la tarjeta registrada de :company. Todo sigue funcionando :days días: actualiza tu tarjeta o paga ahora para que tu equipo no quede en pausa.',
            'action'  => 'Actualizar tarjeta o pagar',
        ],
        'suspended' => [
            'subject' => ':company está en pausa en :app',
            'line'    => 'La suscripción de :app de :company no está activa, así que la app y el panel web están en pausa para tu equipo. No se ha borrado nada: paga para reactivarlo todo al instante.',
            'action'  => 'Pagar ahora',
        ],
        'reactivated' => [
            'subject' => 'Bienvenido de nuevo — :company vuelve a estar activa',
            'line'    => ':company vuelve a estar activa en :app. Tu equipo puede iniciar sesión en la app y en el panel web como antes.',
            'action'  => 'Abrir facturación',
        ],
        'cancel_scheduled' => [
            'subject' => 'Tu cancelación de :app está confirmada',
            'line'    => 'Tu suscripción de :app para :company no se renovará. Todo sigue funcionando hasta el :date. ¿Cambiaste de opinión? Puedes deshacerlo desde Facturación antes de esa fecha.',
            'action'  => 'Abrir facturación',
        ],
        'ended' => [
            'subject' => 'Tu suscripción de :app para :company ha terminado',
            'line'    => 'La suscripción de :app para :company ha terminado y el acceso está en pausa. Guardamos tus datos :keep días: descárgalos desde Facturación o vuelve a suscribirte para continuar donde lo dejaste.',
            'action'  => 'Suscribirse de nuevo',
        ],
    ],

    'platform_alert' => [
        'owner'  => 'Propietario de la empresa: :owner',
        'action' => 'Abrir en el panel de plataforma',
        'signup' => [
            'subject' => 'Nueva alta: :company (pendiente de pago)',
            'line'    => ':company acaba de crear una cuenta y aún no ha pagado.',
        ],
        'first_payment' => [
            'subject' => 'Nuevo cliente pagó: :company',
            'line'    => ':company pagó :amount y está activa hasta el :date.',
        ],
        'renewal_paid' => [
            'subject' => 'Renovación pagada: :company',
            'line'    => ':company pagó :amount y está activa hasta el :date.',
        ],
        'paid_reactivated' => [
            'subject' => 'Pagó y vuelve a estar activa: :company',
            'line'    => ':company pagó :amount y vuelve a estar activa hasta el :date.',
        ],
        'payment_failed' => [
            'subject' => 'Pago fallido: :company',
            'line'    => 'Falló la renovación de :company. Sigue abierta durante el periodo de gracia y se pausa automáticamente si no paga.',
        ],
        'suspended' => [
            'subject' => 'Empresa en pausa: :company',
            'line'    => ':company se pausó automáticamente. Motivo: :reason.',
        ],
        'cancel_scheduled' => [
            'subject' => 'El cliente canceló: :company',
            'line'    => ':company canceló. Sigue funcionando hasta el :date y luego termina.',
        ],
        'ended' => [
            'subject' => 'Suscripción terminada: :company',
            'line'    => 'La suscripción de :company ha terminado. Sus datos se borran automáticamente tras el periodo de conservación salvo que vuelva a suscribirse.',
        ],
        'seats_paid' => [
            'subject' => 'Empleados añadidos: :company',
            'line'    => ':company pagó :amount para pasar de :before a :after empleados (:plan).',
        ],
        'plan_changed' => [
            'subject' => 'Cambio de plan: :company',
            'line'    => ':company pagó :amount y ahora está en :plan con :after empleados.',
        ],
        'seats_failed' => [
            'subject' => 'Falló el pago por más empleados: :company',
            'line'    => ':company intentó pagar :amount por más empleados y el pago falló. No cambió nada: mantiene su plan y sus empleados actuales.',
        ],
        'refunded' => [
            'subject' => 'Reembolso: :company',
            'line'    => 'Se reembolsó :amount a :company.',
        ],
        'manual_payment' => [
            'subject' => 'Pago manual registrado: :company',
            'line'    => ':recorder registró un pago de :amount de :company (:method).',
        ],
        'purged' => [
            'subject' => 'Datos de empresa borrados: :company',
            'line'    => 'Se borraron todos los datos de :company tras terminar su suscripción.',
        ],
    ],
];
