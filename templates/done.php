<?php

declare(strict_types=1);

/** @var string $no */
/** @var string $mail */
/** @var Closure(string): string $h */
?>
<p class="ok">お問い合わせを受け付けました。</p>
<p>受付番号は <strong class="no"><?= $h($no) ?></strong> です。<?= match ($mail) {
    'sent' => '受付のメールをお送りしました。',
    'file' => '試用の設定のため、メールは送っていません。',
    default => '受付のメールをお送りできなかった可能性があるため、この番号をお控えください。',
} ?></p>
<p>この画面を読み込み直しても、もう一度送られることはありません。</p>
<p class="actions"><a href="./">お問い合わせの入力へ戻る</a></p>
