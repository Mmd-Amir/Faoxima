<?php

use Faoxima\Admin\Web\Pages\CustomGatewayTelegramRequest;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Payments\Gateways\CustomGateway\TelegramPresentation;

$telegram = $page['telegram'];
?>
<form class="card custom-api-form cpg-editor" id="gatewayTelegram" method="post" action="#gatewayTelegram" aria-labelledby="gatewayTelegramTitle">
  <?= Csrf::fx_csrf_field() ?>
  <input type="hidden" name="intent" value="<?= CustomGatewayTelegramRequest::INTENT ?>">
  <input type="hidden" name="edit_id" value="<?= (int) $page['editId'] ?>">
  <div class="card__head"><h2 class="card__title" id="gatewayTelegramTitle">ظاهر پرداخت در تلگرام · <?= $esc($current['name']) ?></h2></div>
  <?php if ($telegram['errors'] !== []): ?>
    <div class="alert alert-error" role="alert"><ul class="cpg-errors">
      <?php foreach ($telegram['errors'] as $error): ?><li><?= $esc($error) ?></li><?php endforeach ?>
    </ul></div>
  <?php endif ?>
  <?php if ($telegram['notice'] !== ''): ?>
    <p class="alert alert-success" role="status"><?= $esc($telegram['notice']) ?></p>
  <?php endif ?>
  <p class="cpg-hint">برای استفاده از متن پیش‌فرض، کادر مربوط را خالی بگذارید.</p>
  <?php foreach (TelegramPresentation::BUTTONS as $role => $defaultLabel): ?>
    <fieldset>
      <legend><?= $role === 'pay_link' ? 'دکمهٔ ورود به صفحهٔ پرداخت' : 'دکمهٔ پیگیری وضعیت پرداخت' ?></legend>
      <div class="custom-api-grid">
        <label>متن دکمه
          <input class="form-control" name="telegram_presentation[<?= $esc($role) ?>][label]" maxlength="<?= TelegramPresentation::LABEL_LIMIT ?>" placeholder="<?= $esc($defaultLabel) ?>" value="<?= $esc($telegram['settings'][$role]['label'] ?? '') ?>">
        </label>
        <label>رنگ دکمه
          <select class="form-control" name="telegram_presentation[<?= $esc($role) ?>][color]">
            <?php foreach (TelegramPresentation::COLORS as $color => $name): ?>
              <option value="<?= $esc($color) ?>" <?= ($telegram['settings'][$role]['color'] ?? '') === $color ? 'selected' : '' ?>><?= $esc($name) ?></option>
            <?php endforeach ?>
          </select>
        </label>
      </div>
    </fieldset>
  <?php endforeach ?>
  <label>متن پیام فاکتور هنگام فعال بودن لینک پرداخت
    <textarea class="form-control" name="telegram_presentation[message]" rows="8" maxlength="<?= TelegramPresentation::MESSAGE_LIMIT ?>" placeholder="<?= $esc(TelegramPresentation::MESSAGE_EXAMPLE) ?>" aria-describedby="gatewayTelegramVariables"><?= $esc($telegram['settings']['message'] ?? '') ?></textarea>
  </label>
  <p class="cpg-hint" id="gatewayTelegramVariables">متن ساده بفرستید. <code dir="ltr">{gateway}</code> نام درگاه، <code dir="ltr">{order_id}</code> کد پیگیری، <code dir="ltr">{amount}</code> مبلغ به تومان و <code dir="ltr">{minutes}</code> دقایق باقی‌مانده است.</p>
  <div class="custom-api-buttons"><button class="btn" type="submit">ذخیرهٔ ظاهر پرداخت در تلگرام</button></div>
</form>
