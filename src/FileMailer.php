<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

/** 見本と試験のためのメール。送らずに、ファイルへ書き出す。 */
final class FileMailer implements Mailer
{
    public function __construct(private readonly string $dir)
    {
    }

    public function send(string $to, string $subject, string $body, string $replyTo = ''): bool
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return false;
        }
        $file = $this->dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.txt';
        $text = "To: $to\n" . ($replyTo === '' ? '' : "Reply-To: $replyTo\n") . "Subject: $subject\n\n$body";
        return @file_put_contents($file, $text) !== false;
    }
}
