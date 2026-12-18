<?php

namespace App\Actions;

use App\Exceptions\TestMailException;
use App\Models\ContactMail;
use App\Models\User;
use App\Models\VisualAutomationEmail;

class SendVisualAutomationEmailTestMail extends TestMailSender
{
    /**
     * Send a copy of the email of a send_email node to the address of the user.
     *
     * @throws TestMailException
     */
    public function handle(User $user, VisualAutomationEmail $email): ContactMail
    {
        $email->loadMissing('message.emailIdentity');

        $message = $email->message;
        $emailIdentity = $message?->emailIdentity;

        if ($message === null || $emailIdentity === null) {
            throw TestMailException::noIdentity();
        }

        return $this->dispatchTestMail($user, $email, $message, $emailIdentity);
    }
}
