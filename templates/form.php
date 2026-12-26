<?php

declare(strict_types=1);

use Chiero\ContactForm\InquiryForm;

/** @var array<string, string> $v */
/** @var array<string, string> $errors */
/** @var string $notice */
/** @var string $id */
/** @var string $csrf */
/** @var string $privacyUrl */
/** @var Closure(string): string $h */

$labels = ['name' => 'お名前', 'company' => '会社名', 'email' => 'メールアドレス', 'tel' => '電話番号', 'topic' => 'ご用件', 'message' => 'お問い合わせ内容'];

$attr = static function (string $f) use ($errors): string {
    return isset($errors[$f]) ? ' aria-invalid="true" aria-describedby="e-' . $f . '"' : '';
};
$error = static function (string $f) use ($errors, $h): string {
    return isset($errors[$f]) ? '<p class="error" id="e-' . $f . '">' . $h($errors[$f]) . '</p>' : '';
};
$text = static function (string $f, string $type, string $more, bool $required) use ($labels, $v, $attr, $error, $h): void {
    $mark = $required ? '<span class="must">必須</span>' : '<span class="any">任意</span>';
    echo '<div class="field"><label for="' . $f . '">' . $h($labels[$f]) . $mark . '</label>'
        . '<input id="' . $f . '" name="' . $f . '" type="' . $type . '" value="' . $h($v[$f]) . '"' . ($required ? ' aria-required="true"' : '')
        . ' ' . $more . $attr($f) . '>' . $error($f) . '</div>' . "\n";
};
?>
<?php if ($notice !== ''): ?>
<p class="notice" role="alert"><?= $h($notice) ?></p>
<?php endif ?>
<?php if ($errors !== []): ?>
<div class="notice" role="alert"><p>あと<?= count($errors) ?>か所、ご確認ください。入力した内容は残っています。</p>
<ul>
<?php foreach ($errors as $f => $message): ?>
<li><a href="#<?= $f ?>"><?= $h($message) ?></a></li>
<?php endforeach ?>
</ul></div>
<?php endif ?>
<form method="post" action="./" novalidate>
<input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<input type="hidden" name="submission_id" value="<?= $h($id) ?>">
<?php
$text('name', 'text', 'autocomplete="name"', true);
$text('company', 'text', 'autocomplete="organization"', false);
$text('email', 'email', 'autocomplete="email" inputmode="email"', true);
$text('tel', 'tel', 'autocomplete="tel" inputmode="tel"', false);
?>
<div class="field"><label for="topic">ご用件<span class="must">必須</span></label>
<select id="topic" name="topic" aria-required="true"<?= $attr('topic') ?>>
<option value="">選んでください</option>
<?php foreach (InquiryForm::TOPICS as $topic): ?>
<option<?= $v['topic'] === $topic ? ' selected' : '' ?>><?= $h($topic) ?></option>
<?php endforeach ?>
</select><?= $error('topic') ?></div>
<div class="field"><label for="message">お問い合わせ内容<span class="must">必須</span></label>
<textarea id="message" name="message" rows="7" aria-required="true"<?= $attr('message') ?>><?= "\n" . $h($v['message']) ?></textarea><?= $error('message') ?></div>
<div class="field check"><label for="agree"><input id="agree" name="agree" type="checkbox" value="1"<?= $v['agree'] === '1' ? ' checked' : '' ?> aria-required="true"<?= $attr('agree') ?>> <?php if ($privacyUrl !== ''): ?><a href="<?= $h($privacyUrl) ?>">個人情報の取り扱い</a><?php else: ?>個人情報の取り扱い<?php endif ?>に同意します（お問い合わせへの返事に使います）<span class="must">必須</span></label><?= $error('agree') ?></div>
<div class="trap" aria-hidden="true"><label for="website">この欄は空のままにしてください</label><input id="website" name="website" type="text" tabindex="-1" autocomplete="off"></div>
<p class="actions"><button class="main" name="action" value="confirm">確認へ進む</button></p>
</form>
