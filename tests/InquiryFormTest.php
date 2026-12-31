<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bootstrap.php';

final class InquiryFormTest extends TestCase
{
    private const OK = ['name' => '見本 太郎', 'company' => '', 'email' => 'taro@example.com', 'tel' => '', 'topic' => 'その他', 'message' => '見本の文です。', 'agree' => '1'];

    public function test正しい入力は通る(): void
    {
        [, $errors] = InquiryForm::read(self::OK);
        self::assertSame([], $errors);
    }

    public function test何も入れなければ必須の5か所を伝える(): void
    {
        [, $errors] = InquiryForm::read([]);
        self::assertSame(['name', 'email', 'topic', 'message', 'agree'], array_keys($errors));
    }

    public function test全角のメールと電話は半角に直す(): void
    {
        [$v, $errors] = InquiryForm::read(['email' => '　ｔａｒｏ＠ｅｘａｍｐｌｅ．ｃｏｍ ', 'tel' => '０３ー００００－００００'] + self::OK);
        self::assertSame([], $errors);
        self::assertSame('taro@example.com', $v['email']);
        self::assertSame('03-0000-0000', $v['tel']);
    }

    public function test改行は1種類にそろえ前後の空白を取る(): void
    {
        [$v] = InquiryForm::read(['message' => "　\r\n1行目\r\n2行目\r　"] + self::OK);
        self::assertSame("1行目\n2行目", $v['message']);
    }

    public function test文の途中の見えない文字は残す(): void
    {
        $family = "👨\u{200D}👩\u{200D}👧で使います";
        [$v] = InquiryForm::read(['message' => $family] + self::OK);
        self::assertSame($family, $v['message'], '組み合わせの絵文字を壊さない');
    }

    public function test文字数は見た目の文字で数える(): void
    {
        [, $ok] = InquiryForm::read(['message' => str_repeat('あ', 2000), 'name' => str_repeat('髙', 50)] + self::OK);
        [, $over] = InquiryForm::read(['message' => str_repeat('あ', 2001), 'name' => str_repeat('髙', 51)] + self::OK);
        self::assertSame([], $ok);
        self::assertSame(['name', 'message'], array_keys($over));
        self::assertStringContainsString('2,001文字', $over['message']);
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function 断る入力(): array
    {
        return [
            'メールに別の宛先を足す改行' => ['email', "a@example.com\r\nBcc: b@example.com"],
            'メールが2つ' => ['email', 'a@example.com,b@example.com'],
            'メールに@が無い' => ['email', 'taro.example.com'],
            '名前の途中の改行' => ['name', "見本\n太郎"],
            '電話が短い' => ['tel', '0000'],
            '電話に文字' => ['tel', '電話は03-0000-0000'],
            '選べない用件' => ['topic', '<script>'],
            '配列で送られた名前' => ['name', ['a']],
            '壊れた文字' => ['name', "\xE3\x81"],
            '内容に見えない文字' => ['message', "a\x00b"],
            '空白だけの内容' => ['message', "　 \n　"],
            '幅のない空白だけの名前' => ['name', "\u{200B}\u{200B}"],
            '幅のない空白だけの内容' => ['message', "\u{200B}\n\u{FEFF}"],
        ];
    }

    #[DataProvider('断る入力')]
    public function test合わない入力はその欄だけを断る(string $field, mixed $value): void
    {
        [, $errors] = InquiryForm::read([$field => $value] + self::OK);
        self::assertSame([$field], array_keys($errors));
    }
}
