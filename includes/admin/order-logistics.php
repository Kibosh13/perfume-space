<?php
/** Карточка заказа: онлайн-оплата (Т-Банк) и отправление в службе доставки. Ожидает $o. */
if (($o['type'] ?? 'order') === 'request') return;
$pi = (array)($o['payment_info'] ?? []);
$di = (array)($o['delivery_info'] ?? []);
$sh = (array)($o['shipment'] ?? []);
$carriers_on = enabled_carriers();
$hid = '<input type="hidden" name="order_id" value="' . h($o['id']) . '">';
?>
<?php if (tbank_enabled() || $pi): ?>
<section class="admin-card">
  <h2>Онлайн-оплата</h2>
  <?php if ($pi): $pst = (string)($pi['status'] ?? ''); ?>
    <dl class="kv">
      <div><dt>Статус</dt><dd><?= $pst === 'CONFIRMED' ? '<span class="st st--paid">Оплачено</span>' : h(TBANK_STATUSES[$pst] ?? $pst) ?><?= !empty($pi['paid_at']) ? ' · ' . h($pi['paid_at']) : '' ?></dd></div>
      <?php if (!empty($pi['paid_amount'])): ?><div><dt>Сумма</dt><dd><?= format_price((int)$pi['paid_amount']) ?></dd></div><?php endif; ?>
      <?php if (!empty($pi['url']) && $pst !== 'CONFIRMED'): ?><div><dt>Ссылка</dt><dd><input class="form-control" value="<?= h($pi['url']) ?>" readonly onclick="this.select()"><small class="hint">Отправьте покупателю в мессенджер. Ещё он увидит кнопку «Оплатить» в «Моих заказах».</small></dd></div><?php endif; ?>
      <div><dt>ID платежа</dt><dd class="muted small"><?= h($pi['payment_id'] ?? '') ?></dd></div>
    </dl>
  <?php else: ?>
    <p class="muted">Ссылка на оплату ещё не создавалась.</p>
  <?php endif; ?>
  <div class="btn-row">
    <?php if (order_can_pay($o)): ?>
      <form method="post"><input type="hidden" name="admin_action" value="pay_link"><?= $hid ?><button class="btn btn--primary btn--sm"><?= !empty($pi['url']) ? 'Новая ссылка на оплату' : 'Создать ссылку на оплату' ?></button></form>
    <?php endif; ?>
    <?php if (!empty($pi['payment_id'])): ?>
      <form method="post"><input type="hidden" name="admin_action" value="pay_check"><?= $hid ?><button class="btn btn--line btn--sm">Проверить оплату</button></form>
      <?php if (in_array($pi['status'] ?? '', ['NEW', 'FORM_SHOWED', 'CONFIRMED', 'AUTHORIZED'], true)): ?>
      <form method="post" onsubmit="return confirm('<?= ($pi['status'] ?? '') === 'CONFIRMED' ? 'Вернуть покупателю всю оплату?' : 'Отменить ссылку на оплату?' ?>')"><input type="hidden" name="admin_action" value="pay_cancel"><?= $hid ?><button class="btn btn--ghost btn--sm"><?= ($pi['status'] ?? '') === 'CONFIRMED' ? 'Вернуть деньги' : 'Отменить ссылку' ?></button></form>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($carriers_on || $sh || $di): ?>
<section class="admin-card">
  <h2>Отправление</h2>
  <?php if ($sh): ?>
    <dl class="kv">
      <div><dt>Служба</dt><dd><?= h(CARRIERS[$sh['carrier']] ?? $sh['carrier']) ?></dd></div>
      <div><dt>Трек-номер</dt><dd><?php if (!empty($sh['track'])): ?><?= !empty($sh['track_url']) ? '<a href="' . h($sh['track_url']) . '" target="_blank" rel="noopener">' . h($sh['track']) . '</a>' : h($sh['track']) ?><?php else: ?><span class="muted">ещё не присвоен — нажмите «Обновить статус» через минуту</span><?php endif; ?></dd></div>
      <div><dt>Статус</dt><dd><?= h($sh['text'] ?? '') ?><?= !empty($sh['updated']) ? '<div class="muted small">проверено ' . date('d.m.Y H:i', (int)$sh['updated']) . '</div>' : '' ?></dd></div>
      <div><dt>Создано</dt><dd><?= h($sh['created_at'] ?? '') ?></dd></div>
    </dl>
    <div class="btn-row">
      <a class="btn btn--primary btn--sm" href="/admin.php?label=<?= urlencode($o['id']) ?>" target="_blank">Ярлык для посылки (PDF)</a>
      <form method="post"><input type="hidden" name="admin_action" value="ship_refresh"><?= $hid ?><button class="btn btn--line btn--sm">Обновить статус</button></form>
      <form method="post" onsubmit="return confirm('Отменить отправление в службе доставки?')"><input type="hidden" name="admin_action" value="ship_cancel"><?= $hid ?><button class="btn btn--ghost btn--sm">Отменить отправление</button></form>
    </div>
    <p class="hint">Статус проверяется автоматически раз в час. Когда служба примет посылку, заказ сам станет «Отправлен», когда покупатель заберёт — «Завершён».</p>
  <?php else: ?>
    <?php $dc = (string)($di['carrier'] ?? ''); ?>
    <form method="post" class="form-grid" id="shipForm">
      <input type="hidden" name="admin_action" value="ship_save_delivery"><?= $hid ?>
      <div class="form-group"><label>Служба</label>
        <select class="form-control" name="carrier" id="shipCarrier"><option value="">— выберите —</option><?php foreach (CARRIERS as $k => $n): if (!carrier_enabled($k) && $k !== $dc) continue; ?><option value="<?= $k ?>" <?= $k === $dc ? 'selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select></div>
      <div class="two-col-grid">
        <div class="form-group"><label>Город</label><input class="form-control" name="city" id="shipCity" value="<?= h($di['city'] ?? '') ?>"></div>
        <div class="form-group"><label>Индекс (для Почты)</label><input class="form-control" name="index" value="<?= h($di['index'] ?? '') ?>" maxlength="6"></div>
      </div>
      <div class="form-group"><label>Пункт выдачи</label>
        <div style="display:flex;gap:8px"><input class="form-control" name="point_id" id="shipPoint" value="<?= h($di['point_id'] ?? '') ?>" placeholder="Код пункта"><button type="button" class="btn btn--line btn--sm" data-find-points="shipCarrier|shipCity|shipPoint|shipAddr">Найти</button></div>
        <div class="point-finder" data-for="shipPoint"></div></div>
      <div class="form-group"><label>Адрес пункта / улица, дом, квартира (для Почты)</label><input class="form-control" name="address" id="shipAddr" value="<?= h($di['address'] ?? '') ?>"><input type="hidden" name="point_name" value="<?= h($di['point_name'] ?? '') ?>"><input type="hidden" name="point_type" value="<?= h($di['point_type'] ?? '') ?>"></div>
      <div class="btn-row">
        <button class="btn btn--line btn--sm" type="submit">Сохранить доставку</button>
        <?php if ($dc && carrier_enabled($dc)): ?><button class="btn btn--primary btn--sm" type="submit" name="then_create" value="1">Создать отправление в <?= h(CARRIERS[$dc]) ?></button><?php endif; ?>
      </div>
      <p class="hint">«Создать отправление» оформит посылку в кабинете службы: присвоится трек-номер, его увидит покупатель. Затем распечатайте ярлык и сдайте посылку в пункт приёма.</p>
    </form>
  <?php endif; ?>
  <?php if (!empty($o['shipment_cancelled'])): ?><p class="muted small">Отменённые отправления: <?= h(implode(', ', array_map(fn($x) => (CARRIERS[$x['carrier']] ?? '') . ' ' . ($x['track'] ?? ''), $o['shipment_cancelled']))) ?></p><?php endif; ?>
</section>
<?php endif; ?>
