<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

interface Mailer
{
    /** @return bool 送れた（受け渡せた）時だけ true */
    public function send(string $to, string $subject, string $body, string $replyTo = ''): bool;
}
