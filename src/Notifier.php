<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

/** お問い合わせ1件につき、担当者への知らせと、お客さまへの受付メールを送る。 */
final class Notifier
{
    public function __construct(
        private readonly Mailer $mailer,
        private readonly string $siteName,
        private readonly string $ownerAddress,
    ) {
    }

    /** @param array<string, string> $v */
    public function notify(string $id, array $v): bool
    {
        $no = self::receiptNo($id);

        $toOwner = $this->mailer->send(
            $this->ownerAddress,
            "【お問い合わせ】受付番号 $no",
            "サイトのフォームから、お問い合わせが届きました。\nこのメールに返信すると、お客さまへ届きます。\n\n"
            . "受付番号：$no\nご用件：{$v['topic']}\nお名前：{$v['name']}\n会社名：" . ($v['company'] ?: '（なし）')
            . "\nメール：{$v['email']}\n電話：" . ($v['tel'] ?: '（なし）') . "\n\n{$v['message']}\n",
            $v['email']
        );

        // 受付メールには、入力された文を載せない。
        // 他人のアドレスと宣伝文を入れて、このフォームから迷惑メールを送らせる使い方を防ぐため
        $toCustomer = $this->mailer->send(
            $v['email'],
            "お問い合わせを受け付けました（受付番号 {$no}）",
            "{$this->siteName}です。お問い合わせを受け付けました。\n受付番号：$no\n\n"
            . "内容を確かめて、担当者からご連絡します。\nお心当たりがない時は、このメールを破棄してください。\n"
        );

        return $toOwner && $toCustomer;
    }

    public static function receiptNo(string $id): string
    {
        // 間に「-」を入れる。読み上げやすく、Excel で開いても数字に化けない
        return strtoupper(substr($id, 0, 4) . '-' . substr($id, 4, 4));
    }
}
