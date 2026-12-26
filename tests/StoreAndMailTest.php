<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bootstrap.php';

final class StoreAndMailTest extends TestCase
{
    private const V = ['name' => '髙橋 😀', 'company' => '', 'email' => 'taro@example.com', 'tel' => '', 'topic' => 'その他', 'message' => "1行目\n2行目"];
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/contact-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    private function dsn(): string
    {
        // 本番の設定（DB_DSN）は読まない。試験が本番の表に触れないようにするため
        return getenv('TEST_DB_DSN') ?: "sqlite:{$this->dir}/db.sqlite";
    }

    private function store(): InquiryStore
    {
        return InquiryStore::connect(['db_dsn' => $this->dsn(), 'db_user' => getenv('TEST_DB_USER') ?: '', 'db_password' => getenv('TEST_DB_PASSWORD') ?: '']);
    }

    public function test入れた文字がそのまま戻る(): void
    {
        $id = bin2hex(random_bytes(16));
        $store = $this->store();
        self::assertTrue($store->add($id, self::V, str_repeat('a', 64)));
        $row = array_values(array_filter([...$store->all()], static fn ($r) => $r['submission_id'] === $id))[0];
        self::assertSame(self::V['name'], $row['name']);
        self::assertSame(self::V['message'], $row['message']);
        self::assertSame('pending', $row['mail_status']);
    }

    public function test同じ送信を20の処理から同時に入れても1件だけ残る(): void
    {
        $this->store(); // 表を先に作る
        $id = bin2hex(random_bytes(16));
        $at = sprintf('%.3F', microtime(true) + 2);
        $env = ['DB_DSN' => $this->dsn(), 'DB_USER' => getenv('TEST_DB_USER') ?: '', 'DB_PASSWORD' => getenv('TEST_DB_PASSWORD') ?: '', 'CONFIG_FILE' => '/dev/null'] + getenv();
        $running = [];
        for ($i = 0; $i < 20; $i++) {
            $p = proc_open([PHP_BINARY, __DIR__ . '/bin/add-once.php', $id, $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            $running[] = [$p, $pipes];
        }
        $out = [];
        foreach ($running as [$p, $pipes]) {
            $out[] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            proc_close($p);
        }
        sort($out);
        self::assertSame([...array_fill(0, 19, '0'), '1'], $out);
    }

    public function test同じ番号が無いのに起きた失敗は隠さない(): void
    {
        $this->expectException(\PDOException::class);
        /** @phpstan-ignore argument.type */
        @$this->store()->add(bin2hex(random_bytes(16)), ['name' => null] + self::V, str_repeat('a', 64));
    }

    public function test担当者のメールは返信先がお客さまになる(): void
    {
        $mailer = $this->recorder();
        self::assertTrue((new Notifier($mailer, '見本の工務店', 'owner@example.com'))->notify(str_repeat('ab', 16), self::V));
        [$owner, $customer] = $mailer->sent;
        self::assertSame(['owner@example.com', 'taro@example.com'], [$owner['to'], $owner['replyTo']]);
        self::assertStringContainsString("1行目\n2行目", $owner['body']);
        self::assertSame('taro@example.com', $customer['to']);
        self::assertSame('【お問い合わせ】受付番号 ABAB-ABAB', $owner['subject']);
        self::assertSame('お問い合わせを受け付けました（受付番号 ABAB-ABAB）', $customer['subject']);
        self::assertStringContainsString('ABAB-ABAB', $customer['body']);
    }

    public function test受付メールに入力された文を載せない(): void
    {
        $mailer = $this->recorder();
        (new Notifier($mailer, '見本の工務店', 'owner@example.com'))->notify(str_repeat('ab', 16), ['name' => '宣伝 https://spam.example', 'message' => '宣伝の文'] + self::V);
        self::assertStringNotContainsString('宣伝', $mailer->sent[1]['subject'] . $mailer->sent[1]['body']);
        self::assertStringNotContainsString('spam', $mailer->sent[1]['subject'] . $mailer->sent[1]['body']);
    }

    public function testサーバーのメールは日本語の件名と本文を正しく渡す(): void
    {
        $raw = $this->sendWithServerMailer('taro@example.com');
        [$head, $body] = preg_split('/\r?\n\r?\n/', $raw, 2);
        self::assertStringContainsString('【お問い合わせ】受付番号 ABAB-ABAB', mb_decode_mimeheader($head));
        self::assertMatchesRegularExpression('/^Reply-To: taro@example\.com\r?$/m', $head);
        self::assertSame("本文です。\n2行目\n", base64_decode($body));
    }

    public function testサーバーのメールは改行の混ざった宛先を断る(): void
    {
        self::assertSame('断った', $this->sendWithServerMailer("a@example.com\r\nBcc: b@example.com"));
    }

    public function testCSVはExcelで開けて式を実行しない(): void
    {
        $out = fopen('php://memory', 'w+');
        Csv::write($out, [['submission_id' => str_repeat('ab', 16), 'created_at' => '2030-01-15 10:00:00', 'name' => '=1+1', 'company' => '"引用", 会社',
            'email' => 'a@example.com', 'tel' => '+81-3-0000-0000', 'topic' => 'その他', 'message' => "1行目\n2行目", 'sender_hash' => '', 'mail_status' => 'failed']]);
        rewind($out);
        self::assertSame("\u{FEFF}", fread($out, 3));
        self::assertSame('受付番号', fgetcsv($out, null, ',', '"', '')[0]);
        self::assertSame(['ABAB-ABAB', '2030-01-15 10:00:00', "'=1+1", '"引用", 会社', 'a@example.com', "'+81-3-0000-0000", 'その他', "1行目\n2行目", '失敗'], fgetcsv($out, null, ',', '"', ''));
    }

    public function testCSVは数に見える文字も届いたまま残す(): void
    {
        $out = fopen('php://memory', 'w+');
        $row = ['submission_id' => '1234e567' . str_repeat('0', 24), 'created_at' => '2030-01-15 10:00:00', 'name' => '@見本', 'company' => '-', 'email' => 'a@example.com', 'topic' => 'その他', 'sender_hash' => '', 'mail_status' => 'sent'];
        Csv::write($out, [['tel' => '09000000000', 'message' => '1E5'] + $row, ['tel' => '03-0000-0000', 'message' => '3件ほど'] + $row]);
        rewind($out);
        fgetcsv($out, null, ',', '"', '');
        self::assertSame(['1234-E567', '2030-01-15 10:00:00', "'@見本", "'-", 'a@example.com', "'09000000000", 'その他', "'1E5", '送信済み'], fgetcsv($out, null, ',', '"', ''));
        self::assertSame(['03-0000-0000', 'その他', '3件ほど'], array_slice(fgetcsv($out, null, ',', '"', ''), 5, 3));
    }

    public function testIPv6は前半でまとめて数える(): void
    {
        self::assertSame(App::network('2001:db8:1:2::1'), App::network('2001:db8:1:2:ffff::9'));
        self::assertNotSame(App::network('2001:db8:1:2::1'), App::network('2001:db8:1:3::1'));
        self::assertSame('192.0.2.1', App::network('192.0.2.1'));
        self::assertNotSame(App::network('::ffff:192.0.2.1'), App::network('::ffff:192.0.2.2'));
    }

    private function sendWithServerMailer(string $replyTo): string
    {
        $file = "{$this->dir}/mail.txt";
        $code = 'require $argv[1]; echo (new Chiero\ContactForm\ServerMailer("noreply@example.com"))->send("owner@example.com", "【お問い合わせ】受付番号 ABAB-ABAB", "本文です。\n2行目\n", $argv[2]) ? "" : "断った";';
        $p = proc_open(
            [PHP_BINARY, '-d', 'sendmail_path=' . __DIR__ . '/bin/fake-sendmail.sh', '-r', $code, __DIR__ . '/../src/bootstrap.php', $replyTo],
            [1 => ['pipe', 'w']],
            $pipes,
            null,
            ['FAKE_SENDMAIL_OUT' => $file] + getenv()
        );
        $said = stream_get_contents($pipes[1]);
        proc_close($p);
        return $said !== '' ? $said : (string) file_get_contents($file);
    }

    private function recorder(): Mailer
    {
        return new class () implements Mailer {
            /** @var list<array<string, string>> */
            public array $sent = [];

            public function send(string $to, string $subject, string $body, string $replyTo = ''): bool
            {
                $this->sent[] = compact('to', 'subject', 'body', 'replyTo');
                return true;
            }
        };
    }
}
