<?php

namespace App\Support\Webhooks;

/**
 * The signing secret of the webhook actions of one visual automation. The
 * secret comes from the app key and the automation id, so it needs no
 * storage. A new app key gives each automation a new secret.
 */
class VisualAutomationWebhookSecret
{
    public static function for(int $visualAutomationId): string
    {
        return hash_hmac('sha256', 'visual-automation-webhook:'.$visualAutomationId, (string) config('app.key'));
    }
}
