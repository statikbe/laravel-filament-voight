<?php

namespace Statikbe\FilamentVoight\Notifications\Concerns;

use Illuminate\Notifications\Messages\MailMessage;
use Statikbe\FilamentVoight\Facades\FilamentVoight;

trait FormatsAlertMessages
{
    /**
     * Route the mail through the configured alert mailer and from address, when set.
     */
    protected function configureAlertMail(MailMessage $message): MailMessage
    {
        $mailer = FilamentVoight::config()->getAlertMailer();

        if ($mailer !== null) {
            $message->mailer($mailer);
        }

        $from = FilamentVoight::config()->getAlertMailFrom();

        if ($from !== null) {
            $message->from($from['address'], $from['name']);
        }

        return $message;
    }

    /**
     * Slack mrkdwn treats these three characters as control characters.
     */
    protected function escapeSlack(string $text): string
    {
        return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    }
}
