<?php

namespace App\Services\Notifications;

/** The email budget is used up; nothing was sent to the provider. */
class NotificationQuotaException extends NotificationSendException {}
