<?php
/**
 * Perfume Space — панель управления сайтом (CRM): заказы, клиенты, каталог, контент, SEO, настройки
 */
session_start();
require_once __DIR__ . '/includes/layout.php';

$config = get_site_config();
$products = get_products();
$orders = get_orders();
$reviews = get_reviews();
$products_all = $products;

$default_pass = 'perfume2026';
$flash = '';

// Logout
if (isset($_GET['logout'])) {
    unset($_SESSION['ps_admin_auth']);
    header('Location: /admin.php');
    exit;
}

// Login check
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_login'])) {
    $entered = trim((string)($_POST['password'] ?? ''));
    $saved_hash = $config['admin_password_hash'] ?? '';
    $valid = $saved_hash !== '' ? password_verify($entered, $saved_hash) : ($entered === $default_pass);
    if ($valid) {
        $_SESSION['ps_admin_auth'] = true;
        header('Location: /admin.php');
        exit;
    } else {
        $flash = 'Неверный пароль администратора.';
    }
}

$is_auth = !empty($_SESSION['ps_admin_auth']);

// Защита форм от подделки запросов (CSRF): токен добавляется во все POST-формы автоматически
if (empty($_SESSION['ps_csrf'])) {
    $_SESSION['ps_csrf'] = bin2hex(random_bytes(16));
}
if ($is_auth && $_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['ps_csrf'], (string)($_POST['_csrf'] ?? ''))) {
    http_response_code(400);
    exit('Форма устарела. Обновите страницу и попробуйте ещё раз.');
}
ob_start(fn($html) => preg_replace('/(<form\b[^>]*method="post"[^>]*>)/i', '$1<input type="hidden" name="_csrf" value="' . $_SESSION['ps_csrf'] . '">', $html));

if ($is_auth && isset($_GET['export']) && $_GET['export'] === 'csv') {
    require_once __DIR__ . '/includes/admin-actions.php';
}

if ($is_auth && isset($_GET['report'])) {
    $file = __DIR__ . '/reports/Сверка с Авито.xlsx';
    if (is_file($file)) {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode('Сверка с Авито.xlsx'));
        readfile($file);
        exit;
    }
}

// Оплата и доставка: ярлык PDF, поиск пунктов, загрузка пунктов 5Post (GET)
if ($is_auth && isset($_GET['label'])) {
    $r = shipment_label((string)$_GET['label']);
    while (ob_get_level()) ob_end_clean();
    if ($r['ok']) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="label-' . preg_replace('/[^A-Za-z0-9-]/', '', (string)$_GET['label']) . '.pdf"');
        echo $r['pdf'];
    } else {
        header('Content-Type: text/html; charset=UTF-8');
        echo '<p style="font:16px sans-serif;padding:24px">Не удалось получить ярлык: ' . h($r['error']) . '</p><p style="font:16px sans-serif;padding:0 24px"><a href="javascript:history.back()">← Назад</a></p>';
    }
    exit;
}
if ($is_auth && isset($_GET['ajax'])) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=UTF-8');
    $a = (string)$_GET['ajax'];
    if ($a === 'points') {
        $c = (string)($_GET['carrier'] ?? '');
        $r = $c === 'ozon_from' ? ozon_from_places() : delivery_points($c, (string)($_GET['city'] ?? ''), !empty($_GET['dropoff']));
    } elseif ($a === 'fivepost_sync' && hash_equals($_SESSION['ps_csrf'], (string)($_GET['t'] ?? ''))) {
        $r = fivepost_sync_step(20);
    } else {
        $r = ['ok' => false, 'error' => 'Неизвестный запрос'];
    }
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
    exit;
}

// Действия (POST)
if ($is_auth && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['admin_action'] ?? '';
    require __DIR__ . '/includes/admin-actions.php';
    require __DIR__ . '/includes/admin/actions-core.php';
    require __DIR__ . '/includes/admin/actions-crm.php';
    require __DIR__ . '/includes/admin/actions-integ.php';
    // Возвращаемся на ту же страницу (обычный GET), чтобы обновление страницы не отправляло форму повторно
    if ($flash !== '') {
        $_SESSION['ps_flash'] = $flash;
        $qs = $_GET;
        header('Location: /admin.php' . ($qs ? '?' . http_build_query($qs) : ''));
        exit;
    }
}
if (!empty($_SESSION['ps_flash'])) {
    $flash = $_SESSION['ps_flash'];
    unset($_SESSION['ps_flash']);
}

$tab = $_GET['tab'] ?? 'dashboard';
if ($tab === 'texts') $tab = 'settings';
$pending_reviews = count(array_filter($reviews, fn($r) => ($r['status'] ?? '') === 'pending'));
$new_orders = count(array_filter($orders, fn($o) => ($o['type'] ?? 'order') !== 'request' && order_status($o) === 'new'));
$new_requests = count(array_filter($orders, fn($o) => ($o['type'] ?? '') === 'request' && order_status($o) === 'new'));
$menu = [
    'Главное' => [['dashboard', 'Сводка', '', 0]],
    'Продажи' => [['orders', 'Заказы', '', $new_orders], ['orders&type=request', 'Заявки', '', $new_requests], ['customers', 'Клиенты', '', 0], ['promos', 'Промокоды', '', 0]],
    'Каталог' => [['products', 'Ароматы', '', 0], ['brands', 'Бренды', '', 0], ['collections', 'Подборки и SEO-страницы', '', 0], ['reviews', 'Отзывы', '', $pending_reviews]],
    'Контент' => [['articles', 'Библиотека парфюмера', '', 0], ['pages', 'Страницы и документы', '', 0]],
    'Настройки' => [['settings&sub=home', 'Главная и тексты', '', 0], ['settings&sub=promo', 'Акции и бонусы', '', 0], ['settings&sub=seo', 'SEO', '', 0], ['settings&sub=contacts', 'Контакты и реквизиты', '', 0], ['settings&sub=shipping', 'Оплата и доставка', '', 0], ['settings&sub=access', 'Уведомления и доступ', '', 0], ['settings&sub=closed', 'Закрыть сайт', '', 0]],
];
$is_active = function (string $key) use ($tab) {
    parse_str('tab=' . $key, $q);
    if (($q['tab'] ?? '') !== $tab && !($q['tab'] === 'products' && $tab === 'product')) return false;
    foreach (['type', 'sub'] as $k) {
        if (isset($q[$k]) && ($_GET[$k] ?? ($k === 'sub' ? 'home' : '')) !== $q[$k]) return false;
        if (!isset($q[$k]) && $k === 'type' && $tab === 'orders' && ($_GET['type'] ?? '') === 'request') return false;
    }
    return true;
};
$q = trim((string)($_GET['q'] ?? ''));
$bFilter = trim((string)($_GET['brand'] ?? ''));
$filtered_products = array_filter($products, function ($p) use ($q, $bFilter) {
    if ($bFilter !== '' && ($p['brand'] ?? '') !== $bFilter) return false;
    if ($q !== '' && mb_stripos(($p['name'] ?? '') . ' ' . ($p['brand'] ?? ''), $q, 0, 'UTF-8') === false) return false;
    if (($_GET['f'] ?? '') === 'out' && !empty($p['in_stock'])) return false;
    if (($_GET['f'] ?? '') === 'nodesc' && (!empty($p['accords']) || !empty($p['description']))) return false;
    if (($_GET['f'] ?? '') === 'nophoto' && !empty($p['image'])) return false;
    return true;
});
$per_page = 50;
$p_pages = max(1, (int)ceil(count($filtered_products) / $per_page));
$p_page = max(1, min($p_pages, (int)($_GET['p'] ?? 1)));
$display_products = array_slice($filtered_products, ($p_page - 1) * $per_page, $per_page);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Админка — Perfume Space</title>
  <meta name="robots" content="noindex, nofollow">
  <link rel="icon" type="image/png" href="/assets/img/favicon.png">
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Manrope:wght@400;500;600;700&family=Caveat:wght@500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/assets/css/style.css') ?>">
  <link rel="stylesheet" href="/assets/css/admin.css?v=<?= @filemtime(__DIR__ . '/assets/css/admin.css') ?>">
</head>
<body class="adm">
<?php if (!$is_auth): ?>
  <main class="adm-login">
    <form method="post" class="admin-card form-grid">
      <a href="/" class="adm-brand"><img src="/assets/img/logo-white.png" alt="" width="46" height="40"><span>Perfume Space</span></a>
      <h1>Вход в панель управления</h1>
      <?php if ($flash !== ''): ?><div class="flash-banner flash-banner--err"><?= h($flash) ?></div><?php endif; ?>
      <input type="hidden" name="admin_login" value="1">
      <div class="form-group"><label>Пароль</label><input type="password" name="password" class="form-control" autocomplete="current-password" required autofocus></div>
      <button type="submit" class="btn btn--primary">Войти</button>
    </form>
  </main>
<?php else: ?>
  <div class="adm-shell">
    <aside class="adm-side" id="admSide">
      <a href="/admin.php" class="adm-brand"><img src="/assets/img/logo-white.png" alt="" width="40" height="34"><span>Perfume Space</span></a>
      <nav>
        <?php foreach ($menu as $group => $items): ?>
          <div class="adm-side__group"><?= h($group) ?></div>
          <?php foreach ($items as [$key, $label, , $badge]): ?>
            <a href="/admin.php?tab=<?= h($key) ?>" class="<?= $is_active($key) ? 'is-active' : '' ?>"><?= h($label) ?><?php if ($badge): ?><b class="adm-badge"><?= $badge ?></b><?php endif; ?></a>
          <?php endforeach; ?>
        <?php endforeach; ?>
      </nav>
      <div class="adm-side__foot">
        <a href="/" target="_blank">Открыть сайт ↗</a>
        <a href="/admin.php?logout=1">Выйти</a>
      </div>
    </aside>
    <div class="adm-main">
      <div class="adm-topbar"><button type="button" class="adm-burger" onclick="document.getElementById('admSide').classList.toggle('is-open')">☰ Меню</button><span>Perfume Space · админка</span></div>
      <?php if (empty($config['admin_password_hash'])): ?>
        <div class="flash-banner flash-banner--warn">Вход по стандартному паролю. <a href="/admin.php?tab=settings&sub=access">Смените пароль</a> — это займёт минуту.</div>
      <?php endif; ?>
      <?php if (maintenance_enabled()): ?>
        <div class="flash-banner flash-banner--warn">Сайт закрыт для посетителей — они видят заглушку «<?= h(($config['maintenance']['title'] ?? '') ?: 'Сайт скоро откроется') ?>». <a href="/admin.php?tab=settings&sub=closed">Открыть сайт</a></div>
      <?php endif; ?>
      <?php if ($flash !== ''): ?><div class="flash-banner"><?= h($flash) ?></div><?php endif; ?>
      <?php
        $views = ['dashboard' => 'dashboard', 'orders' => 'orders', 'customers' => 'customers', 'articles' => 'articles', 'settings' => 'settings', 'products' => 'products', 'reviews' => 'reviews'];
        if (isset($views[$tab])) {
            if ($tab === 'products') echo '<div class="adm-page-head"><h1>Ароматы <sup class="muted">' . count($products) . '</sup></h1></div>';
            if ($tab === 'reviews') echo '<div class="adm-page-head"><h1>Отзывы</h1></div>';
            include __DIR__ . '/includes/admin/' . $views[$tab] . '.php';
        } elseif (in_array($tab, ['product', 'brands', 'collections', 'promos', 'pages'], true)) {
            include __DIR__ . '/includes/admin-views.php';
        } else {
            include __DIR__ . '/includes/admin/dashboard.php';
        }
      ?>
    </div>
  </div>
<?php endif; ?>
<?php if ($is_auth): ?>
<script>
// Поиск пунктов выдачи / приёма: data-find-points="служба|поле города|поле кода|поле адреса|1 (пункты приёма)"
document.addEventListener('click', async (e) => {
  const b = e.target.closest('[data-find-points]');
  if (!b) return;
  const [carrierRef, cityId, targetId, addrId, dropoff] = b.dataset.findPoints.split('|');
  const sel = document.getElementById(carrierRef);
  const carrier = sel ? sel.value : carrierRef;
  const city = (document.getElementById(cityId) || {}).value || '';
  const box = b.closest('.form-group').querySelector('.point-finder');
  if (!carrier) { box.innerHTML = '<p class="muted">Выберите службу</p>'; return; }
  if (!city && carrier !== 'ozon_from') { box.innerHTML = '<p class="muted">Укажите город</p>'; return; }
  box.innerHTML = '<p class="muted">Ищем…</p>';
  const r = await fetch('/admin.php?' + new URLSearchParams({ ajax: 'points', carrier, city, dropoff: dropoff || '' })).then((x) => x.json()).catch(() => ({ ok: false, error: 'Нет связи' }));
  if (!r.ok) { box.innerHTML = '<p class="muted">' + (r.error || 'Ошибка') + '</p>'; return; }
  if (r.post) { box.innerHTML = '<p class="muted">Для Почты укажите индекс и адрес — пункт выбирать не нужно.</p>'; return; }
  const esc = (s) => String(s || '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
  const draw = (q) => {
    const words = q.toLowerCase().split(/\s+/).filter(Boolean);
    const list = r.points.filter((p) => words.every((w) => (p.address + ' ' + p.name + ' ' + p.id).toLowerCase().includes(w)));
    box.querySelector('.pf-list').innerHTML = list.slice(0, 80).map((p, i) => `<button type="button" class="pf-item" data-i="${r.points.indexOf(p)}"><b>${esc(p.address || p.name)}</b><span>${esc(p.name)} · ${esc(p.id)}${p.hours ? ' · ' + esc(p.hours) : ''}</span></button>`).join('') || '<p class="muted">Ничего не найдено</p>';
  };
  box.innerHTML = `<input class="form-control pf-q" placeholder="Фильтр: улица, метро (найдено ${r.points.length})"><div class="pf-list"></div>`;
  draw('');
  box.querySelector('.pf-q').addEventListener('input', (ev) => draw(ev.target.value));
  box.querySelector('.pf-list').addEventListener('click', (ev) => {
    const it = ev.target.closest('.pf-item'); if (!it) return;
    const p = r.points[Number(it.dataset.i)];
    document.getElementById(targetId).value = p.id;
    const form = b.closest('form');
    if (addrId && document.getElementById(addrId)) document.getElementById(addrId).value = p.address;
    if (form.elements.point_name) form.elements.point_name.value = p.name;
    if (form.elements.point_type) form.elements.point_type.value = p.type || '';
    box.innerHTML = '<p class="ok-line">Выбран: ' + esc(p.name) + ', ' + esc(p.address) + ' — не забудьте сохранить</p>';
  });
});
// Загрузка всех пунктов 5Post частями
document.getElementById('fpSync')?.addEventListener('click', async (e) => {
  const b = e.target, msg = document.getElementById('fpSyncMsg');
  b.disabled = true;
  for (let i = 0; i < 40; i++) {
    const r = await fetch('/admin.php?ajax=fivepost_sync&t=' + encodeURIComponent(b.dataset.t)).then((x) => x.json()).catch(() => ({ ok: false, error: 'Нет связи' }));
    if (!r.ok) { msg.textContent = 'Ошибка: ' + r.error; break; }
    if (r.done) { msg.textContent = 'Готово: ' + r.count + ' пунктов в ' + r.cities + ' городах'; break; }
    msg.textContent = 'Загружено страниц ' + r.page + ' из ' + r.pages + '…';
  }
  b.disabled = false;
});
</script>
<?php endif; ?>
</body>
</html>
