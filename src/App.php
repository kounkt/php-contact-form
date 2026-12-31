<?php

declare(strict_types=1);

namespace Chiero\ContactForm;

use Throwable;

/** 入力 → 確認 → 完了 の流れ。 */
final class App
{
    private const EMPTY = ['name' => '', 'company' => '', 'email' => '', 'tel' => '', 'topic' => '', 'message' => '', 'agree' => ''];

    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config)
    {
    }

    public function run(): void
    {
        $this->startSession();
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET' || $method === 'HEAD') {
            $this->show();
            return;
        }
        if ($method !== 'POST') {
            header('Allow: GET, HEAD, POST');
            http_response_code(405);
            return;
        }

        $action = $_POST['action'] ?? '';
        $id = self::id($_POST['submission_id'] ?? '');

        $token = $_POST['csrf'] ?? '';
        if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
            // 長く開いたままの画面から送られた時もここに来る。打った文は消さずに返す
            [$v] = InquiryForm::read($_POST);
            $this->showForm($v, [], 'まだ送られていません。画面を開いてから時間が経ったか、ブラウザの Cookie が止められています。内容をご確認のうえ、もう一度お進みください。', 403);
            return;
        }

        match ($action) {
            'confirm' => $this->confirm($id),
            'back' => $this->redirect('edit', $id),
            'send' => $this->send($id),
            default => $this->showForm(self::EMPTY, [], 'もう一度お試しください。', 400),
        };
    }

    /** 画面はどれも GET で出す。POST の後は必ず移るので、「戻る」や再読み込みでブラウザの警告が出ない */
    private function show(): void
    {
        $confirm = self::id($_GET['confirm'] ?? '');
        $edit = self::id($_GET['edit'] ?? '');

        // どのお問い合わせの完了かを番号で持つ。タブを2つ使っても、別の受付番号に替わらない
        $done = self::id($_GET['done'] ?? '');

        if ($done !== '' && in_array($done, $_SESSION['sent'], true)) {
            $this->render('done', ['no' => Notifier::receiptNo($done), 'mail' => $_SESSION['mail_status'][$done] ?? '']);
        } elseif ($confirm !== '' && in_array($confirm, $_SESSION['sent'], true)) {
            $this->redirect('done', $confirm);
        } elseif ($confirm !== '' && ($_SESSION['drafts'][$confirm]['ready'] ?? false)) {
            $this->render('confirm', ['v' => $_SESSION['drafts'][$confirm]['v'], 'id' => $confirm]);
        } elseif ($edit !== '' && isset($_SESSION['drafts'][$edit])) {
            $d = $_SESSION['drafts'][$edit];
            $this->showForm($d['v'], $d['errors'], $d['notice'], id: $edit);
        } else {
            $this->showForm(self::EMPTY);
        }
    }

    private function confirm(string $id): void
    {
        // 送り終えた画面へ戻って書き直した時は、別のお問い合わせとして扱う
        if ($id === '' || in_array($id, $_SESSION['sent'], true)) {
            $id = bin2hex(random_bytes(16));
        }
        [$v, $errors] = InquiryForm::read($_POST);

        // 人には見えない欄。埋まっていたら自動の書き込みの疑い。
        // ブラウザの自動入力の事もあるので、捨てずに理由を伝えて入力へ戻す
        $notice = ($_POST['website'] ?? '') === '' ? ''
            : 'まだ送られていません。自動入力と区別できなかったため、もう一度「確認へ進む」を押してください。';
        $ready = $errors === [] && $notice === '';

        unset($_SESSION['drafts'][$id]);
        $_SESSION['drafts'][$id] = ['v' => $v, 'errors' => $errors, 'notice' => $notice, 'ready' => $ready];
        $_SESSION['drafts'] = array_slice($_SESSION['drafts'], -5, null, true);
        $this->redirect($ready ? 'confirm' : 'edit', $id);
    }

    private function send(string $id): void
    {
        // 二度押し・再読み込み・「戻る」からの送り直しは、完了の画面へ送るだけ
        if ($id !== '' && in_array($id, $_SESSION['sent'], true)) {
            $this->redirect('done', $id);
            return;
        }
        // 確認した内容はサーバー側に持っているので、確認の後に書き換えられない
        $draft = $_SESSION['drafts'][$id] ?? null;
        if ($draft === null || !$draft['ready']) {
            [$v] = InquiryForm::read($_POST);
            $this->showForm($v, [], 'まだ送られていません。内容をご確認のうえ、もう一度「確認へ進む」を押してください。', 409);
            return;
        }
        $v = $draft['v'];

        try {
            $store = InquiryStore::connect($this->config);
            $isNew = $this->addWithinLimit($store, $id, $v);
        } catch (Throwable $e) {
            error_log('contact-form: 保存できませんでした: ' . $e->getMessage());
            $this->showForm($v, [], '保存できませんでした。入力した内容は残っています。時間をおいて、もう一度お試しください。', 500, $id);
            return;
        }

        if ($isNew === null) {
            $this->showForm($v, [], '短い時間に続けて届いたため、受付を止めています。少し時間をおいて、もう一度お試しください。', 429, $id);
            return;
        }

        // 保存が先、メールは後。メールが失敗しても、お問い合わせは残る
        $_SESSION['mail_status'][$id] = $isNew ? $this->notify($store, $id, $v) : '';

        $_SESSION['sent'] = array_slice([...$_SESSION['sent'], $id], -20);
        $_SESSION['mail_status'] = array_intersect_key($_SESSION['mail_status'], array_flip($_SESSION['sent']));
        unset($_SESSION['drafts'][$id]);
        $this->redirect('done', $id);
    }

    /**
     * 件数を数えてから保存するまでを、1人ずつ順番に進める（同時に送って制限をすり抜けるのを防ぐ）。
     *
     * @param array<string, string> $v
     * @return bool|null 新しく保存＝true／もう在る＝false／件数の制限＝null
     */
    private function addWithinLimit(InquiryStore $store, string $id, array $v): ?bool
    {
        $f = fopen($this->config['key_file'], 'c+');
        if ($f === false || !flock($f, LOCK_EX)) {
            throw new \RuntimeException('鍵のファイルを開けません');
        }
        try {
            $key = (string) stream_get_contents($f);
            if (strlen($key) !== 64) {
                $key = bin2hex(random_bytes(32));
                ftruncate($f, 0);
                rewind($f);
                fwrite($f, $key);
                fflush($f);
                chmod($this->config['key_file'], 0600);
            }
            // 接続元のアドレスは、そのまま残さない。件数を数えるための、元に戻しにくい値だけを持つ
            $sender = hash_hmac('sha256', self::network($_SERVER['REMOTE_ADDR'] ?? ''), $key);
            if (!$store->exists($id) && $store->countRecent($sender, $this->config['limit_seconds']) >= $this->config['limit_count']) {
                return null;
            }
            return $store->add($id, $v, $sender);
        } finally {
            fclose($f);
        }
    }

    /** IPv6 は1つの契約に多くのアドレスが付くので、前半（/64）でまとめて数える */
    public static function network(string $address): string
    {
        $bin = @inet_pton($address);
        $isV6 = $bin !== false && strlen($bin) === 16 && !str_starts_with($bin, str_repeat("\0", 10) . "\xFF\xFF");
        return $isV6 ? bin2hex(substr($bin, 0, 8)) : $address;
    }

    /** @param array<string, string> $v */
    private function notify(InquiryStore $store, string $id, array $v): string
    {
        try {
            $real = $this->config['mail_mode'] === 'mail';
            $mailer = $real
                ? new ServerMailer($this->config['mail_from'])
                : new FileMailer($this->config['mail_dir']);
            $ok = (new Notifier($mailer, $this->config['site_name'], $this->config['mail_to']))->notify($id, $v);
            $status = $ok ? ($real ? 'sent' : 'file') : 'failed';
            $store->setMailStatus($id, $status);
            if (!$ok) {
                error_log('contact-form: メールを送れませんでした。受付番号 ' . Notifier::receiptNo($id));
            }
            return $status;
        } catch (Throwable $e) {
            error_log('contact-form: 知らせの途中で止まりました。受付番号 ' . Notifier::receiptNo($id) . ': ' . $e->getMessage());
            return 'failed';
        }
    }

    private function redirect(string $screen, string $value): void
    {
        header("Location: ?$screen=$value", true, 303);
    }

    private static function id(mixed $value): string
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{32}\z/', $value) === 1 ? $value : '';
    }

    /**
     * @param array<string, string> $v
     * @param array<string, string> $errors
     */
    private function showForm(array $v, array $errors = [], string $notice = '', int $status = 200, string $id = ''): void
    {
        http_response_code($status);
        $this->render('form', [
            'v' => $v, 'errors' => $errors, 'notice' => $notice,
            'id' => $id !== '' ? $id : bin2hex(random_bytes(16)),
        ]);
    }

    /** @param array<string, mixed> $vars */
    private function render(string $template, array $vars): void
    {
        header('Content-Type: text/html; charset=UTF-8');
        $vars += ['siteName' => $this->config['site_name'], 'csrf' => $_SESSION['csrf'], 'privacyUrl' => $this->config['privacy_url']];
        (static function (string $__template, array $__vars): void {
            extract($__vars);
            require __DIR__ . '/../templates/layout.php';
        })($template, $vars);
    }

    private function startSession(): void
    {
        session_name('contact');
        session_start([
            'use_strict_mode' => true,
            'use_only_cookies' => true,
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => ($_SERVER['HTTPS'] ?? 'off') !== 'off' && ($_SERVER['HTTPS'] ?? '') !== '',
        ]);
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
        $_SESSION['drafts'] ??= [];
        $_SESSION['sent'] ??= [];
        $_SESSION['mail_status'] ??= [];
    }
}
