<?php
/** Настройки → Оплата и доставка: ключи Т-Банка и служб доставки, отправитель, упаковка */
$pay = (array)($config['pay'] ?? []);
$del = (array)($config['delivery'] ?? []);
$tb = (array)($pay['tbank'] ?? []);
$cr = fn(string $k) => (array)($del['carriers'][$k] ?? []);
$snd = (array)($del['sender'] ?? []);
$pkg = (array)($del['package'] ?? []);
$val = fn($v) => h((string)($v ?? ''));
/** Поле секрета: значение не выводим, показываем последние 4 символа */
$secret = function (string $label, string $name, $current, string $hint = '') {
    $cur = (string)($current ?? '');
    $ph = $cur !== '' ? 'сохранён: ••••' . mb_substr($cur, -4) . ' — оставьте пустым, чтобы не менять' : 'не задан';
    return '<div class="form-group"><label>' . h($label) . '</label><input class="form-control" type="password" name="' . h($name) . '" autocomplete="new-password" placeholder="' . h($ph) . '">' . ($hint ? '<small class="hint">' . $hint . '</small>' : '') . '</div>';
};
$text = fn(string $label, string $name, $value, string $hint = '', string $ph = '', string $id = '') => '<div class="form-group"><label>' . h($label) . '</label><input class="form-control" name="' . h($name) . '" value="' . h((string)($value ?? '')) . '" placeholder="' . h($ph) . '"' . ($id ? ' id="' . h($id) . '"' : '') . '>' . ($hint ? '<small class="hint">' . $hint . '</small>' : '') . '</div>';
$onoff = fn(string $name, $on, string $label) => '<label class="switch-line"><input type="checkbox" name="' . h($name) . '" value="1" ' . (!empty($on) ? 'checked' : '') . '> ' . h($label) . '</label>';
$fp_meta = cache_get('fivepost_meta', 365 * 86400);
$services = ['tbank' => 'Т-Банк'] + CARRIERS;
$ready = ['tbank' => tbank_enabled()] + array_map(fn($k) => carrier_enabled($k), array_combine(array_keys(CARRIERS), array_keys(CARRIERS)));
?>
<section class="admin-card">
  <h2>Проверка подключений</h2>
  <p class="muted">Нажмите, чтобы сайт обратился к службе с сохранёнными ключами. Результат появится вверху страницы. Сначала сохраните ключи внизу.</p>
  <div class="btn-row">
    <?php foreach ($services as $k => $n): ?>
      <form method="post"><input type="hidden" name="admin_action" value="integ_test"><input type="hidden" name="svc" value="<?= $k ?>"><button class="btn btn--line btn--sm"><?= $ready[$k] ? '● ' : '' ?>Проверить <?= h($n) ?></button></form>
    <?php endforeach; ?>
  </div>
  <p class="hint">● — включено на сайте. Журнал обращений к службам (для разработчика): data/integrations.log на сервере.</p>
</section>

<form method="post" class="settings-form" id="shipSettings">
  <input type="hidden" name="admin_action" value="save_shipping">

  <section class="admin-card form-grid">
    <h2>Онлайн-оплата: Т-Банк</h2>
    <?= $onoff('pay[tbank][enabled]', $tb['enabled'] ?? false, 'Принимать оплату на сайте') ?>
    <div class="two-col-grid">
      <?= $text('Terminal key (ключ терминала)', 'pay[tbank][terminal]', $tb['terminal'] ?? '', 'Личный кабинет Т-Бизнес → Интернет-эквайринг → Магазины → Терминалы. Тестовый терминал заканчивается на DEMO.') ?>
      <?= $secret('Пароль терминала', 'pay[tbank][password]', $tb['password'] ?? '', 'Там же, рядом с Terminal key.') ?>
    </div>
    <p class="hint">Адрес для уведомлений об оплате (<code><?= h(site_url_base()) ?>/pay-notify.php</code>) сайт передаёт банку сам — в кабинете ничего настраивать не нужно. Оплаченный заказ сам получает статус «Оплачен».</p>
    <h3>Чеки (54-ФЗ)</h3>
    <?= $onoff('pay[tbank][receipt]', $tb['receipt'] ?? true, 'Передавать состав заказа для чека (Т-Чек)') ?>
    <p class="hint">В чеке будет каждая позиция заказа, например «Атомайзер Tom Ford Lost Cherry 5 мл», с ценой после всех скидок. Нужны подключённые «Чеки от Т-Банка» (Т-Чек) — иначе банк отклонит платёж.</p>
    <?= $text('Слово перед названием аромата в чеке', 'pay[tbank][receipt_prefix]', $tb['receipt_prefix'] ?? 'Атомайзер', 'Например: «Атомайзер» → «Атомайзер Tom Ford Lost Cherry 10 мл».') ?>
    <div class="two-col-grid">
      <div class="form-group"><label>Система налогообложения</label><select class="form-control" name="pay[tbank][receipt_taxation]">
        <?php foreach (['usn_income' => 'УСН «доходы»', 'usn_income_outcome' => 'УСН «доходы минус расходы»', 'osn' => 'ОСН', 'esn' => 'ЕСХН', 'patent' => 'Патент'] as $k => $l): ?><option value="<?= $k ?>" <?= ($tb['receipt_taxation'] ?? 'usn_income') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
      <div class="form-group"><label>НДС</label><select class="form-control" name="pay[tbank][receipt_vat]">
        <?php foreach (['none' => 'Без НДС', 'vat0' => '0%', 'vat5' => '5%', 'vat7' => '7%', 'vat10' => '10%', 'vat20' => '20%', 'vat22' => '22%'] as $k => $l): ?><option value="<?= $k ?>" <?= ($tb['receipt_vat'] ?? 'none') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    </div>
  </section>

  <section class="admin-card form-grid">
    <h2>Отправитель и посылка</h2>
    <p class="muted">Эти данные уходят в службы доставки при создании отправления.</p>
    <div class="two-col-grid">
      <?= $text('Контактное лицо', 'delivery[sender][name]', $snd['name'] ?? '', '', 'Имя Фамилия') ?>
      <?= $text('Компания / ИП', 'delivery[sender][company]', $snd['company'] ?? ($config['legal']['entity'] ?? '')) ?>
      <?= $text('Телефон отправителя', 'delivery[sender][phone]', $snd['phone'] ?? ($config['contacts']['phone'] ?? '')) ?>
      <?= $text('ИНН', 'delivery[sender][inn]', $snd['inn'] ?? ($config['legal']['inn'] ?? '')) ?>
      <?= $text('Город, откуда отправляете', 'delivery[sender][city]', $snd['city'] ?? '', 'По нему ищутся пункты приёма ниже.', 'Москва', 'senderCity') ?>
      <?= $text('Индекс', 'delivery[sender][index]', $snd['index'] ?? '') ?>
    </div>
    <?= $text('Адрес', 'delivery[sender][address]', $snd['address'] ?? '', '', 'Улица, дом') ?>
    <h3>Размер и вес посылки</h3>
    <div class="two-col-grid">
      <?= $text('Вес упаковки, г', 'delivery[package][base_weight]', $pkg['base_weight'] ?? 150) ?>
      <?= $text('Вес одного флакона, г', 'delivery[package][item_weight]', $pkg['item_weight'] ?? 60, 'Вес посылки = упаковка + флаконы × количество (с пробниками).') ?>
    </div>
    <div class="three-col-grid">
      <?= $text('Длина, см', 'delivery[package][length]', $pkg['length'] ?? 20) ?>
      <?= $text('Ширина, см', 'delivery[package][width]', $pkg['width'] ?? 15) ?>
      <?= $text('Высота, см', 'delivery[package][height]', $pkg['height'] ?? 10) ?>
    </div>
  </section>

  <?php $c = $cr('cdek'); ?>
  <section class="admin-card form-grid">
    <h2>СДЭК</h2>
    <?= $onoff('delivery[carriers][cdek][enabled]', $c['enabled'] ?? false, 'Показывать СДЭК при оформлении заказа') ?>
    <div class="two-col-grid">
      <?= $text('Account (идентификатор)', 'delivery[carriers][cdek][account]', $c['account'] ?? '', 'Кабинет СДЭК → Интеграция → Ключи API.') ?>
      <?= $secret('Secure password', 'delivery[carriers][cdek][password]', $c['password'] ?? '') ?>
    </div>
    <?= $onoff('delivery[carriers][cdek][test]', $c['test'] ?? false, 'Тестовый режим (учебная среда СДЭК, заказы не настоящие)') ?>
    <div class="form-group"><label>Пункт СДЭК, куда вы сдаёте посылки (код)</label>
      <div style="display:flex;gap:8px"><input class="form-control" name="delivery[carriers][cdek][from_point]" id="cdekFrom" value="<?= $val($c['from_point'] ?? '') ?>" placeholder="Например, MSK123"><button type="button" class="btn btn--line btn--sm" data-find-points="cdek|senderCity|cdekFrom||1">Найти</button></div>
      <div class="point-finder"></div></div>
  </section>

  <?php $c = $cr('pochta'); ?>
  <section class="admin-card form-grid">
    <h2>Почта России</h2>
    <?= $onoff('delivery[carriers][pochta][enabled]', $c['enabled'] ?? false, 'Показывать Почту России при оформлении заказа') ?>
    <?= $secret('Токен авторизации приложения', 'delivery[carriers][pochta][token]', $c['token'] ?? '', 'otpravka.pochta.ru → Настройки → API.') ?>
    <div class="two-col-grid">
      <?= $text('Логин от otpravka.pochta.ru', 'delivery[carriers][pochta][login]', $c['login'] ?? '', 'Почта требует и токен, и логин с паролем кабинета.') ?>
      <?= $secret('Пароль от otpravka.pochta.ru', 'delivery[carriers][pochta][password]', $c['password'] ?? '') ?>
      <?= $text('Индекс отделения, где сдаёте посылки', 'delivery[carriers][pochta][from_index]', $c['from_index'] ?? '', 'Должен быть добавлен в кабинете как место приёма.') ?>
      <div class="form-group"><label>Вид отправления</label><select class="form-control" name="delivery[carriers][pochta][mail_type]">
        <?php foreach (['POSTAL_PARCEL' => 'Посылка', 'ONLINE_PARCEL' => 'Посылка онлайн', 'PARCEL_CLASS_1' => 'Посылка 1 класса', 'ECOM' => 'ЕКОМ'] as $k => $l): ?><option value="<?= $k ?>" <?= ($c['mail_type'] ?? 'POSTAL_PARCEL') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    </div>
  </section>

  <?php $c = $cr('yandex'); ?>
  <section class="admin-card form-grid">
    <h2>Яндекс Доставка</h2>
    <?= $onoff('delivery[carriers][yandex][enabled]', $c['enabled'] ?? false, 'Показывать Яндекс Доставку при оформлении заказа') ?>
    <?= $secret('Токен (OAuth)', 'delivery[carriers][yandex][token]', $c['token'] ?? '', 'Кабинет Яндекс Доставки → Интеграция → Токен для API.') ?>
    <div class="form-group"><label>Точка, куда вы сдаёте посылки (ID)</label>
      <div style="display:flex;gap:8px"><input class="form-control" name="delivery[carriers][yandex][source_station]" id="yaFrom" value="<?= $val($c['source_station'] ?? '') ?>" placeholder="ID склада или пункта приёма"><button type="button" class="btn btn--line btn--sm" data-find-points="yandex|senderCity|yaFrom||1">Найти</button></div>
      <div class="point-finder"></div></div>
  </section>

  <?php $c = $cr('ozon'); ?>
  <section class="admin-card form-grid">
    <h2>Ozon Доставка</h2>
    <?= $onoff('delivery[carriers][ozon][enabled]', $c['enabled'] ?? false, 'Показывать Ozon при оформлении заказа') ?>
    <div class="two-col-grid">
      <?= $text('Client ID', 'delivery[carriers][ozon][client_id]', $c['client_id'] ?? '', 'Кабинет Ozon Доставки → Управление частными приложениями.') ?>
      <?= $secret('Client Secret', 'delivery[carriers][ozon][client_secret]', $c['client_secret'] ?? '') ?>
    </div>
    <div class="form-group"><label>Место сдачи посылок (fromPlaceId)</label>
      <div style="display:flex;gap:8px"><input class="form-control" name="delivery[carriers][ozon][from_place_id]" id="ozFrom" value="<?= $val($c['from_place_id'] ?? '') ?>"><button type="button" class="btn btn--line btn--sm" data-find-points="ozon_from|senderCity|ozFrom">Найти</button></div>
      <div class="point-finder"></div></div>
  </section>

  <?php $c = $cr('fivepost'); ?>
  <section class="admin-card form-grid">
    <h2>5Post</h2>
    <?= $onoff('delivery[carriers][fivepost][enabled]', $c['enabled'] ?? false, 'Показывать 5Post при оформлении заказа') ?>
    <div class="two-col-grid">
      <?= $secret('API-ключ (consumer key)', 'delivery[carriers][fivepost][api_key]', $c['api_key'] ?? '', 'Выдаёт менеджер 5Post.') ?>
      <?= $text('ID склада (partnerLocationId)', 'delivery[carriers][fivepost][warehouse_id]', $c['warehouse_id'] ?? '', 'Склад, откуда 5Post забирает посылки. Можно зарегистрировать ниже.') ?>
    </div>
    <p class="hint">Пункты 5Post: <?= $fp_meta ? 'загружено ' . (int)$fp_meta['count'] . ' в ' . (int)$fp_meta['cities'] . ' городах, ' . date('d.m.Y', (int)$fp_meta['at']) : '<b>ещё не загружены</b> — без этого покупатель не увидит пункты' ?>.
      <button type="button" class="btn btn--line btn--sm" id="fpSync" data-t="<?= h($_SESSION['ps_csrf']) ?>">Загрузить пункты 5Post</button> <span id="fpSyncMsg" class="muted"></span></p>
  </section>

  <div class="sticky-save"><button type="submit" class="btn btn--primary">Сохранить</button></div>
</form>

<form method="post" class="admin-card form-grid">
  <input type="hidden" name="admin_action" value="fivepost_warehouse">
  <h2>Зарегистрировать склад в 5Post</h2>
  <p class="muted">Нужно один раз, если у вас ещё нет ID склада 5Post. Укажите адрес, откуда 5Post будет забирать посылки.</p>
  <div class="two-col-grid">
    <?= $text('Город', 'wh[city]', $snd['city'] ?? '') ?>
    <?= $text('Индекс', 'wh[index]', $snd['index'] ?? '') ?>
    <?= $text('Регион', 'wh[region]', '', '', 'Москва') ?>
    <?= $text('Код региона', 'wh[region_code]', '', '', '77') ?>
    <?= $text('Федеральный округ', 'wh[federal_district]', '', '', 'Центральный') ?>
    <?= $text('Улица', 'wh[street]', '') ?>
    <?= $text('Дом', 'wh[house]', '') ?>
    <?= $text('Координаты', 'wh[coordinates]', '', 'Широта, долгота — можно скопировать из Яндекс Карт', '55.75, 37.61') ?>
    <?= $text('Телефон', 'wh[phone]', $snd['phone'] ?? '') ?>
    <?= $text('Часовой пояс', 'wh[time_zone]', '+03:00') ?>
  </div>
  <button class="btn btn--line btn--sm">Зарегистрировать склад</button>
</form>
