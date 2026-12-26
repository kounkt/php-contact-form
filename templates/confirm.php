<?php

declare(strict_types=1);

/** @var array<string, string> $v */
/** @var string $id */
/** @var string $csrf */
/** @var Closure(string): string $h */

$rows = ['お名前' => $v['name'], '会社名' => $v['company'], 'メールアドレス' => $v['email'], '電話番号' => $v['tel'], 'ご用件' => $v['topic'], 'お問い合わせ内容' => $v['message']];
?>
<p>まだ送られていません。内容をご確認のうえ、「この内容で送る」を押してください。</p>
<dl>
<?php foreach ($rows as $label => $value): ?>
<div><dt><?= $h($label) ?></dt><dd><?= $value === '' ? '<span class="none">入力なし</span>' : nl2br($h($value)) ?></dd></div>
<?php endforeach ?>
</dl>
<form method="post" action="./">
<input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<input type="hidden" name="submission_id" value="<?= $h($id) ?>">
<?php /* 時間が経って確認の記録が消えた時に、打った文を入力の画面へ戻すため。保存には使わない */ ?>
<?php foreach ($v as $field => $value): ?>
<input type="hidden" name="<?= $h($field) ?>" value="<?= $h($value) ?>">
<?php endforeach ?>
<p class="actions"><button class="main" name="action" value="send">この内容で送る</button>
<button name="action" value="back">入力に戻って直す</button></p>
</form>
