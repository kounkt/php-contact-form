<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

use CurlHandle;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/bootstrap.php';

/** 本物のサーバーを起動し、ブラウザと同じ順番で送って確かめる。 */
final class HttpTest extends TestCase
{
    private const INPUT = ['name' => '見本 太郎', 'company' => '', 'email' => 'taro@example.com', 'tel' => '', 'topic' => 'その他', 'message' => "1行目\n2行目", 'agree' => '1'];

    private string $dir;
    private string $url;
    /** @var resource */
    private $server;
    /** @var array<string, string> */
    private array $cookies = [];

    protected function setUp(): void
    {
        $this->start([]);
    }

    protected function tearDown(): void
    {
        $this->stop();
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $options
     */
    private function start(array $env, array $options = []): void
    {
        $this->cookies = [];
        $this->dir = sys_get_temp_dir() . '/contact-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($s, false);
        fclose($s);
        $this->url = "http://$address/";
        $base = ['DB_DSN' => "sqlite:{$this->dir}/db.sqlite", 'DB_USER' => '', 'DB_PASSWORD' => ''];
        // MySQL の時も、試験ごとに空の表から始める
        // 下で表を消すので、本番の設定（DB_DSN や config.local.php）は決して読まない
        if (getenv('TEST_DB_DSN') !== false) {
            $base = ['DB_DSN' => getenv('TEST_DB_DSN'), 'DB_USER' => (string) getenv('TEST_DB_USER'), 'DB_PASSWORD' => (string) getenv('TEST_DB_PASSWORD')];
            (new \PDO($base['DB_DSN'], $base['DB_USER'], $base['DB_PASSWORD']))->exec('DROP TABLE IF EXISTS inquiries');
        }
        $all = $env + $base + ['CONFIG_FILE' => '/dev/null', 'MAIL_MODE' => 'file', 'LIMIT_COUNT' => '5', 'LIMIT_SECONDS' => '600', 'PRIVACY_URL' => '', 'MAIL_DIR' => "{$this->dir}/mail", 'KEY_FILE' => "{$this->dir}/key", 'PHP_CLI_SERVER_WORKERS' => '8'] + getenv();
        $this->config = $all;
        $this->server = proc_open(
            ['setsid', PHP_BINARY, '-d', "session.save_path={$this->dir}", '-d', "error_log={$this->dir}/error.log", ...$options, '-S', $address, '-t', __DIR__ . '/../public'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$this->dir}/server.log", 'w']],
            $pipes,
            null,
            $all
        );
        for ($i = 0; $i < 100; $i++) {
            if (@fsockopen('tcp://' . $address)) {
                return;
            }
            usleep(50_000);
        }
        self::fail('サーバーが起動しない');
    }

    /** @var array<string, string> */
    private array $config = [];

    private function stop(): void
    {
        $pid = proc_get_status($this->server)['pid'];
        posix_kill(-$pid, SIGTERM); // 手伝いの処理もまとめて止める
        proc_close($this->server);
    }

    public function test入力から完了まで進むと1件残りメールが2通出る(): void
    {
        [$id, $csrf] = $this->toConfirm();
        self::assertCount(0, $this->rows(), '確認の画面では、まだ保存しない');
        $r = $this->post(['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf]);
        self::assertSame(303, $r['status']);
        $done = $this->get("?done=$id");
        self::assertStringContainsString(Notifier::receiptNo($id), $done['body']);
        self::assertStringContainsString('メールは送っていません', $done['body'], '試用の設定では、送ったと言わない');
        self::assertSame(['1行目' . "\n" . '2行目'], array_column($this->rows(), 'message'));
        self::assertSame(['file'], array_column($this->rows(), 'mail_status'));
        self::assertCount(2, $this->mails());
    }

    public function test送るボタンを同時に20回押しても1件とメール2通だけ(): void
    {
        [$id, $csrf] = $this->toConfirm();
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < 20; $i++) {
            $handles[] = $h = $this->request('', ['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf]);
            curl_multi_add_handle($multi, $h);
        }
        do {
            curl_multi_exec($multi, $active);
            curl_multi_select($multi, 0.1);
        } while ($active);
        $codes = array_map(static fn ($h) => curl_getinfo($h, CURLINFO_RESPONSE_CODE), $handles);
        self::assertSame(array_fill(0, 20, 303), $codes, 'どの1回も、完了の画面へ進む');
        self::assertCount(1, $this->rows());
        self::assertCount(2, $this->mails());
    }

    public function test完了の画面から戻って書き直すと別の1件として届く(): void
    {
        [$id, $csrf] = $this->toConfirm();
        $this->post(['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf]);
        $r = $this->follow($this->post(['action' => 'confirm', 'submission_id' => $id, 'csrf' => $csrf, 'message' => '追加の質問'] + self::INPUT));
        $newId = $this->hidden($r['body'], 'submission_id');
        self::assertNotSame($id, $newId);
        $this->post(['action' => 'send', 'submission_id' => $newId, 'csrf' => $csrf]);
        self::assertEqualsCanonicalizing(["1行目\n2行目", '追加の質問'], array_column($this->rows(), 'message'));
    }

    public function test確認の後に中身を書き換えて送っても確認した内容が残る(): void
    {
        [$id, $csrf] = $this->toConfirm();
        $this->post(['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf, 'message' => '書き換え', 'email' => 'b@example.com']);
        self::assertSame(['taro@example.com'], array_column($this->rows(), 'email'));
        self::assertSame(["1行目\n2行目"], array_column($this->rows(), 'message'));
    }

    public function test入力に戻ると打った文が残っている(): void
    {
        [$id, $csrf] = $this->toConfirm();
        $body = $this->follow($this->post(['action' => 'back', 'submission_id' => $id, 'csrf' => $csrf]))['body'];
        self::assertStringContainsString('value="見本 太郎"', $body);
        self::assertStringContainsString("1行目\n2行目</textarea>", $body);
        self::assertStringContainsString('<option selected>その他', $body);
    }

    public function test直す所があると欄の横に理由が出て文が残り送る事はできない(): void
    {
        $r = $this->confirm(['email' => 'taro'] + self::INPUT);
        self::assertStringContainsString('id="e-email"', $r['body']);
        self::assertStringContainsString('aria-describedby="e-email"', $r['body']);
        self::assertStringContainsString('value="見本 太郎"', $r['body']);
        $send = $this->post(['action' => 'send', 'submission_id' => $this->hidden($r['body'], 'submission_id'), 'csrf' => $this->hidden($r['body'], 'csrf')]);
        self::assertSame(409, $send['status'], '確認の画面を飛ばして送っても、受け付けない');
        self::assertCount(0, $this->rows());
    }

    public function test送った後に確認の画面へ戻ると完了へ移る(): void
    {
        [$id, $csrf] = $this->toConfirm();
        $this->post(['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf]);
        self::assertSame("?done=$id", $this->get("?confirm=$id")['location']);
    }

    public function testタブを2つ使っても完了の画面の受付番号は替わらない(): void
    {
        [$first, $csrf] = $this->toConfirm();
        [$second] = $this->toConfirm();
        $this->post(['action' => 'send', 'submission_id' => $first, 'csrf' => $csrf]);
        $this->post(['action' => 'send', 'submission_id' => $second, 'csrf' => $csrf]);
        self::assertStringContainsString(Notifier::receiptNo($first), $this->get("?done=$first")['body']);
        self::assertStringContainsString(Notifier::receiptNo($second), $this->get("?done=$second")['body']);
        $this->cookies = [];
        self::assertStringNotContainsString('受け付けました', $this->get("?done=$first")['body'], '別のブラウザでは見えない');
    }

    public function test人の確認の画面は番号を知っていても見えない(): void
    {
        [$id] = $this->toConfirm();
        $this->cookies = [];
        self::assertStringNotContainsString('見本 太郎', $this->get("?confirm=$id")['body'] . $this->get("?edit=$id")['body']);
    }

    public function testタグを入れても画面では文字のまま(): void
    {
        $bad = '"><script>alert(1)</script>';
        $confirm = $this->confirm(['name' => $bad, 'message' => $bad] + self::INPUT)['body'];
        $form = $this->confirm(['name' => $bad, 'message' => "</textarea>$bad", 'email' => ''] + self::INPUT)['body'];
        foreach ([$confirm, $form] as $body) {
            self::assertStringNotContainsString('<script', $body);
            self::assertStringContainsString('&lt;script&gt;', $body);
        }
    }

    public function testよそのサイトから送らせる事はできない(): void
    {
        [$id] = $this->toConfirm();
        self::assertSame(403, $this->post(['action' => 'send', 'submission_id' => $id, 'csrf' => 'x'])['status']);
        self::assertCount(0, $this->rows());
    }

    /** 確認の画面を開いたまま時間が経ち、サーバー側の記録が消えた時 */
    #[TestWith(['send'])]
    #[TestWith(['back'])]
    public function test確認の画面で時間が経っても打った文は残る(string $action): void
    {
        $page = $this->confirm(self::INPUT)['body'];
        // 本物の画面に在る欄だけを送る
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $page, $m);
        $fields = array_combine($m[1], array_map(static fn ($s) => htmlspecialchars_decode($s, ENT_QUOTES), $m[2]));
        $this->cookies = [];
        $r = $this->post(['action' => $action] + $fields);
        self::assertSame(403, $r['status']);
        self::assertStringContainsString('まだ送られていません', $r['body']);
        self::assertStringContainsString('value="見本 太郎"', $r['body']);
        self::assertStringContainsString("1行目\n2行目</textarea>", $r['body']);
        self::assertCount(0, $this->rows());
    }

    public function test画面を守る設定が付いている(): void
    {
        $h = $this->request('', null);
        $head = '';
        curl_setopt($h, CURLOPT_HEADERFUNCTION, static function ($h, string $line) use (&$head): int {
            $head .= strtolower($line);
            return strlen($line);
        });
        $this->execute($h);
        self::assertMatchesRegularExpression('/set-cookie: contact=[^\r]+httponly; samesite=lax/', $head);
        self::assertStringContainsString("frame-ancestors 'none'", $head);
        self::assertStringContainsString('cache-control: no-store', $head);
    }

    public function test機械が見えない欄を埋めたら進めない(): void
    {
        $r = $this->confirm(['website' => 'https://spam.example'] + self::INPUT);
        self::assertStringContainsString('もう一度「確認へ進む」を押してください', $r['body']);
        self::assertStringNotContainsString('spam.example', $r['body']);
    }

    public function test続けて6件目は止め内容は残す(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            [$id, $csrf] = $this->toConfirm();
            $r = $this->post(['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf]);
            self::assertSame($i <= 5 ? 303 : 429, $r['status'], "{$i}件目");
        }
        self::assertStringContainsString('value="見本 太郎"', $r['body']);
        self::assertCount(5, $this->rows());
    }

    public function test別々のブラウザから同時に12件送っても5件で止まる(): void
    {
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < 12; $i++) {
            $this->cookies = [];
            [$id, $csrf] = $this->toConfirm();
            $handles[] = $h = $this->request('', ['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf]);
            curl_multi_add_handle($multi, $h);
        }
        do {
            curl_multi_exec($multi, $active);
            curl_multi_select($multi, 0.1);
        } while ($active);
        $codes = array_count_values(array_map(static fn ($h) => curl_getinfo($h, CURLINFO_RESPONSE_CODE), $handles));
        ksort($codes);
        self::assertSame([303 => 5, 429 => 7], $codes);
        self::assertCount(5, $this->rows());
        self::assertCount(10, $this->mails());
    }

    public function test本当に送る設定ではお客さまと担当者へ渡して送信済みになる(): void
    {
        $this->stop();
        $this->start(['MAIL_MODE' => 'mail', 'FAKE_SENDMAIL_OUT' => '/dev/null'], ['-d', 'sendmail_path=' . __DIR__ . '/bin/fake-sendmail.sh']);
        [$id, $csrf] = $this->toConfirm();
        $done = $this->follow($this->post(['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf]));
        self::assertStringContainsString('受付のメールをお送りしました', $done['body']);
        self::assertSame(['sent'], array_column($this->rows(), 'mail_status'));
    }

    public function testメールが送れなくてもお問い合わせは残る(): void
    {
        $this->stop();
        $this->start(['MAIL_DIR' => '/dev/null/mail']);
        [$id, $csrf] = $this->toConfirm();
        self::assertSame(303, $this->post(['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf])['status']);
        self::assertSame(['failed'], array_column($this->rows(), 'mail_status'));
        self::assertStringContainsString('この番号をお控えください', $this->get("?done=$id")['body']);
    }

    public function test保存できない時は受け付けたと言わず中の事情も見せない(): void
    {
        $this->stop();
        $this->start(['DB_DSN' => 'sqlite:/dev/null/secret-place.sqlite']);
        [$id, $csrf] = $this->toConfirm();
        $r = $this->post(['action' => 'send', 'submission_id' => $id, 'csrf' => $csrf]);
        self::assertSame(500, $r['status']);
        self::assertStringContainsString('保存できませんでした', $r['body']);
        self::assertStringNotContainsString('secret-place', $r['body']);
        self::assertStringNotContainsString('受け付けました', $this->get("?done=$id")['body']);
    }

    public function test知らない操作とメソッドは断る(): void
    {
        $csrf = $this->hidden($this->get()['body'], 'csrf');
        self::assertSame(400, $this->post(['action' => 'delete', 'csrf' => $csrf])['status']);
        $h = $this->request('', null);
        curl_setopt($h, CURLOPT_CUSTOMREQUEST, 'DELETE');
        self::assertSame(405, $this->execute($h)['status']);
    }

    /** @return array{0: string, 1: string} 送信の番号と合い札 */
    private function toConfirm(): array
    {
        $r = $this->confirm(self::INPUT);
        self::assertSame(200, $r['status']);
        self::assertStringContainsString('まだ送られていません', $r['body']);
        return [$this->hidden($r['body'], 'submission_id'), $this->hidden($r['body'], 'csrf')];
    }

    /**
     * @param array<string, string> $input
     * @return array{status: int, body: string, location: string}
     */
    private function confirm(array $input): array
    {
        $form = $this->get()['body'];
        return $this->follow($this->post(['action' => 'confirm', 'submission_id' => $this->hidden($form, 'submission_id'), 'csrf' => $this->hidden($form, 'csrf')] + $input));
    }

    /**
     * @param array{status: int, body: string, location: string} $r
     * @return array{status: int, body: string, location: string}
     */
    private function follow(array $r): array
    {
        self::assertSame(303, $r['status']);
        return $this->get($r['location']);
    }

    private function hidden(string $body, string $name): string
    {
        self::assertSame(1, preg_match('/name="' . $name . '" value="([0-9a-f]+)"/', $body, $m));
        return $m[1];
    }

    /** @return array{status: int, body: string, location: string} */
    private function get(string $path = ''): array
    {
        return $this->execute($this->request($path, null));
    }

    /**
     * @param array<string, string> $data
     * @return array{status: int, body: string, location: string}
     */
    private function post(array $data): array
    {
        return $this->execute($this->request('', $data));
    }

    /** @param array<string, string>|null $data */
    private function request(string $path, ?array $data): CurlHandle
    {
        $h = curl_init($this->url . $path);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIE => implode('; ', array_map(static fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies)),
            CURLOPT_HEADERFUNCTION => function ($h, string $line): int {
                if (preg_match('/^Set-Cookie: ([^=]+)=([^;]+)/i', $line, $m) === 1) {
                    $this->cookies[$m[1]] = $m[2];
                }
                return strlen($line);
            }]);
        if ($data !== null) {
            curl_setopt($h, CURLOPT_POSTFIELDS, http_build_query($data));
        }
        return $h;
    }

    /** @return array{status: int, body: string, location: string} */
    private function execute(CurlHandle $h): array
    {
        $body = curl_exec($h);
        self::assertIsString($body, curl_error($h));
        // 移り先は「?done=…」のような相対の形だけ。よそのサイトへは移らない
        $location = substr((string) curl_getinfo($h, CURLINFO_REDIRECT_URL), strlen($this->url));
        return ['status' => curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'body' => $body, 'location' => $location];
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return [...InquiryStore::connect(['db_dsn' => $this->config['DB_DSN'], 'db_user' => $this->config['DB_USER'], 'db_password' => $this->config['DB_PASSWORD']])->all()];
    }

    /** @return list<string> */
    private function mails(): array
    {
        return glob("{$this->dir}/mail/*.txt") ?: [];
    }
}
