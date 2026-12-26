<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

/** レンタルサーバーの mail() で送る。 */
final class ServerMailer implements Mailer
{
    public function __construct(private readonly string $from)
    {
    }

    public function send(string $to, string $subject, string $body, string $replyTo = ''): bool
    {
        // 宛先や差出人に改行が混ざると、別の宛先を足されてしまう。ここでも必ず止める
        foreach ([$to, $this->from, $replyTo, $subject] as $line) {
            if (preg_match('/[\r\n\x00]/', $line) === 1) {
                return false;
            }
        }
        $headers = [
            'From' => $this->from,
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
        ];
        if ($replyTo !== '') {
            $headers['Reply-To'] = $replyTo;
        }
        return mail(
            $to,
            mb_encode_mimeheader($subject, 'UTF-8', 'B'),
            chunk_split(base64_encode($body), 76, "\n"),
            $headers
        );
    }
}
