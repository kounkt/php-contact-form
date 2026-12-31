<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

/** 入力を整え、決まりに合うかを確かめる。画面もデータベースも知らない。 */
final class InquiryForm
{
    public const TOPICS = ['見積もりの相談', '工事の内容について', '採用について', 'その他'];
    public const FIELDS = ['name', 'company', 'email', 'tel', 'topic', 'message', 'agree'];

    /**
     * @param array<mixed> $post
     * @return array{0: array<string, string>, 1: array<string, string>} 整えた値と、欄ごとの直し方
     */
    public static function read(array $post): array
    {
        $v = [];
        foreach (self::FIELDS as $field) {
            $raw = $post[$field] ?? '';
            // name[]=… のような配列や、壊れた文字は空として扱う
            $v[$field] = is_string($raw) && mb_check_encoding($raw, 'UTF-8') ? $raw : '';
        }

        foreach (['name', 'company', 'email', 'tel', 'topic', 'agree'] as $field) {
            $v[$field] = self::trim($v[$field]);
        }
        $v['message'] = self::trim(str_replace(["\r\n", "\r"], "\n", $v['message']));

        // 全角で打たれたメールと電話番号は、怒らずに半角へ直す
        $v['email'] = mb_convert_kana($v['email'], 'as');
        $v['tel'] = str_replace(['ー', '−', '―', '‐', '－'], '-', $v['tel']);
        $v['tel'] = mb_convert_kana($v['tel'], 'as');

        return [$v, self::check($v)];
    }

    /**
     * @param array<string, string> $v
     * @return array<string, string>
     */
    private static function check(array $v): array
    {
        $e = [];

        if ($v['name'] === '') {
            $e['name'] = 'お名前を入力してください。';
        } elseif (mb_strlen($v['name']) > 50) {
            $e['name'] = 'お名前は50文字までで入力してください。';
        } elseif (self::hasControl($v['name'])) {
            $e['name'] = 'お名前に使えない文字が入っています。';
        }

        if (mb_strlen($v['company']) > 100) {
            $e['company'] = '会社名は100文字までで入力してください。';
        } elseif (self::hasControl($v['company'])) {
            $e['company'] = '会社名に使えない文字が入っています。';
        }

        if ($v['email'] === '') {
            $e['email'] = 'メールアドレスを入力してください。';
        } elseif (strlen($v['email']) > 254 || filter_var($v['email'], FILTER_VALIDATE_EMAIL) === false) {
            $e['email'] = 'メールアドレスの形をご確認ください（例：taro@example.com）。';
        }

        if ($v['tel'] !== '') {
            $digits = preg_replace('/[^0-9]/', '', $v['tel']);
            if (preg_match('/\A\+?[0-9() \-]+\z/', $v['tel']) !== 1 || strlen($digits) < 10 || strlen($digits) > 15 || strlen($v['tel']) > 30) {
                $e['tel'] = '電話番号は市外局番から入力してください（例：03-0000-0000）。';
            }
        }

        if (!in_array($v['topic'], self::TOPICS, true)) {
            $e['topic'] = 'ご用件を選んでください。';
        }

        if ($v['message'] === '') {
            $e['message'] = 'お問い合わせ内容を入力してください。';
        } elseif (mb_strlen($v['message']) > 2000) {
            $e['message'] = sprintf('お問い合わせ内容は2,000文字までです（今は%s文字）。', number_format(mb_strlen($v['message'])));
        } elseif (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v['message']) === 1) {
            $e['message'] = 'お問い合わせ内容に使えない文字が入っています。';
        }

        if ($v['agree'] !== '1') {
            $e['agree'] = '個人情報の取り扱いに同意のうえ、チェックを入れてください。';
        }

        return $e;
    }

    /** 前後の空白を取る。幅のない空白など、目に見えない文字も空白として扱う（見えない文字だけの名前を通さない） */
    private static function trim(string $s): string
    {
        $blank = '[\s\x{3000}\x{00AD}\x{200B}-\x{200F}\x{2060}\x{2800}\x{3164}\x{FEFF}]+';
        return (string) preg_replace("/\\A$blank|$blank\\z/u", '', $s);
    }

    private static function hasControl(string $s): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $s) === 1;
    }
}
