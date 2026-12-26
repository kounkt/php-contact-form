<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

/** Excel でそのまま開ける CSV を書く。 */
final class Csv
{
    private const HEAD = ['受付番号', '受付日時', 'お名前', '会社名', 'メール', '電話', 'ご用件', '内容', 'メールの状態'];
    private const STATUS = ['sent' => '送信済み', 'failed' => '失敗', 'pending' => '未確認', 'file' => '送っていない（試用の設定）'];

    /**
     * @param resource $out
     * @param iterable<array<string, mixed>> $rows
     */
    public static function write($out, iterable $rows): void
    {
        fwrite($out, "\u{FEFF}"); // 付けないと Excel で文字化けする
        self::line($out, self::HEAD);
        foreach ($rows as $r) {
            self::line($out, array_map(self::safe(...), [
                Notifier::receiptNo((string) $r['submission_id']), (string) $r['created_at'], $r['name'], $r['company'],
                $r['email'], $r['tel'], $r['topic'], $r['message'], self::STATUS[$r['mail_status']] ?? $r['mail_status'],
            ]));
        }
    }

    /**
     * Excel は「=」などで始まる文を式として実行し、数字だけの文を数に変える（09000000000 → 9000000000）。
     * どちらも先頭に ' を付けて、届いた文字のまま残す
     */
    private static function safe(string $s): string
    {
        return preg_match('/\A(?:[=+\-@\t\r]|[0-9.]+(?:E[0-9]+)?\z)/i', $s) === 1 ? "'" . $s : $s;
    }

    /**
     * @param resource $out
     * @param list<string> $cells
     */
    private static function line($out, array $cells): void
    {
        fputcsv($out, $cells, ',', '"', '', "\r\n");
    }
}
