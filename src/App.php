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
            isset($_GET['done']) && isset($_SESSION['last_sent']) ? $this->showDone() : $this->showForm(self::EMPTY);
            return;
        }
        if ($method !== 'POST') {
            header('Allow: GET, HEAD, POST');
            http_response_code(405);
            return;
        }

        $action = $_POST['action'] ?? '';
        $id = $_POST['submission_id'] ?? '';
        if (!is_string($id) || preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1) {
            $id = '';
        }

        $token = $_POST['csrf'] ?? '';
        if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
            // 長く開いたままの画面から送られた時もここに来る。打った文は消さずに返す
            [$v] = InquiryForm::read($_POST);
            $this->showForm($v, [], '画面を開いてから時間が経ったため、送信を止めました。内容をご確認のうえ、もう一度お進みください。', 403);
            return;
        }

        match ($action) {
            'confirm' => $this->confirm($id),
            'back' => $this->showForm($_SESSION['drafts'][$id] ?? self::EMPTY, id: $id),
            'send' => $this->send($id),
            default => $this->showForm(self::EMPTY, [], 'もう一度お試しください。', 400),
        };
    }

    private function confirm(string $id): void
    {
        [$v, $errors] = InquiryForm::read($_POST);
        if ($errors !== []) {
            $this->showForm($v, $errors, '', 422, $id);
            return;
        }
        // 人には見えない欄。埋まっていたら自動の書き込みの疑い。
        // ブラウザの自動入力の事もあるので、捨てずに理由を伝えて入力へ戻す
        if (($_POST['website'] ?? '') !== '') {
            $this->showForm($v, [], '自動の入力と見分けられませんでした。お手数ですが、もう一度「確認へ進む」を押してください。', 422, $id);
            return;
        }
        // 送り終えた画面へ戻って書き直した時は、別のお問い合わせとして扱う
        if ($id === '' || in_array($id, $_SESSION['sent'], true)) {
            $id = bin2hex(random_bytes(16));
        }
        unset($_SESSION['drafts'][$id]);
        $_SESSION['drafts'][$id] = $v;
        $_SESSION['drafts'] = array_slice($_SESSION['drafts'], -5, null, true);
        $this->render('confirm', ['v' => $v, 'id' => $id]);
    }

    private function send(string $id): void
    {
        // 二度押し・再読み込み・「戻る」からの送り直しは、完了の画面へ送るだけ
        if ($id !== '' && in_array($id, $_SESSION['sent'], true)) {
            $this->redirectToDone($id);
            return;
        }
        // 確認した内容はサーバー側に持っているので、確認の後に書き換えられない
        $v = $_SESSION['drafts'][$id] ?? null;
        if ($v === null) {
            $this->showForm(self::EMPTY, [], '確認した内容が見つかりませんでした。お手数ですが、もう一度入力してください。', 409);
            return;
        }

        try {
            $store = InquiryStore::connect($this->config);
            $sender = $this->senderHash();
            if (!$store->exists($id) && $store->countRecent($sender, $this->config['limit_seconds']) >= $this->config['limit_count']) {
                $this->showForm($v, [], '短い時間に続けて届いたため、受付を止めています。少し時間をおいて、もう一度お試しください。', 429, $id);
                return;
            }
            $isNew = $store->add($id, $v, $sender);
        } catch (Throwable $e) {
            error_log('contact-form: 保存できませんでした: ' . $e->getMessage());
            $this->showForm($v, [], '保存できませんでした。入力した内容は残っています。時間をおいて、もう一度お試しください。', 500, $id);
            return;
        }

        // 保存が先、メールは後。メールが失敗しても、お問い合わせは残る
        $_SESSION['mail_ok'] = $isNew && $this->notify($store, $id, $v);

        $_SESSION['sent'] = array_slice([...$_SESSION['sent'], $id], -20);
        unset($_SESSION['drafts'][$id]);
        $this->redirectToDone($id);
    }

    /** @param array<string, string> $v */
    private function notify(InquiryStore $store, string $id, array $v): bool
    {
        try {
            $mailer = $this->config['mail_mode'] === 'mail'
                ? new ServerMailer($this->config['mail_from'])
                : new FileMailer($this->config['mail_dir']);
            $ok = (new Notifier($mailer, $this->config['site_name'], $this->config['mail_to']))->notify($id, $v);
            $store->setMailStatus($id, $ok ? 'sent' : 'failed');
            if (!$ok) {
                error_log('contact-form: メールを送れませんでした。受付番号 ' . Notifier::receiptNo($id));
            }
            return $ok;
        } catch (Throwable $e) {
            error_log('contact-form: 知らせの途中で止まりました。受付番号 ' . Notifier::receiptNo($id) . ': ' . $e->getMessage());
            return false;
        }
    }

    private function redirectToDone(string $id): void
    {
        $_SESSION['last_sent'] = $id;
        header('Location: ?done=1', true, 303);
    }

    private function showDone(): void
    {
        $this->render('done', ['no' => Notifier::receiptNo($_SESSION['last_sent']), 'mailOk' => $_SESSION['mail_ok'] ?? false]);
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
        $vars += ['siteName' => $this->config['site_name'], 'csrf' => $_SESSION['csrf']];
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
    }

    /** 接続元のアドレスは、そのまま残さない。件数を数えるための、元に戻しにくい値だけを持つ */
    private function senderHash(): string
    {
        $file = $this->config['key_file'];
        $key = is_file($file) ? (string) file_get_contents($file) : '';
        if (strlen($key) !== 64) {
            $f = fopen($file, 'c+');
            if ($f === false || !flock($f, LOCK_EX)) {
                throw new \RuntimeException('鍵のファイルを作れません');
            }
            $key = (string) stream_get_contents($f);
            if (strlen($key) !== 64) {
                $key = bin2hex(random_bytes(32));
                ftruncate($f, 0);
                rewind($f);
                fwrite($f, $key);
                chmod($file, 0600);
            }
            fclose($f);
        }
        return hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', $key);
    }
}
