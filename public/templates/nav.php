<?php
?>
<script src="/assets/js/ui.js?v=<?= \VetBoard\Assets::version('/assets/js/ui.js') ?>" defer></script>
<div class="navbar">
    <div class="navbar-brand">
        <img src="/assets/img/kvb_logo.png" alt="KVB">
    </div>
    <?php if (!empty($useAppSidebar)): ?>
    <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Toggle menu" aria-expanded="false" aria-controls="appSidebar">
        <span></span><span></span><span></span>
    </button>
    <?php endif; ?>
    <button type="button" class="navbar-toggle" id="navbarToggle" aria-label="Toggle menu" aria-expanded="false" aria-controls="navbarUser">
        <span></span><span></span><span></span>
    </button>
    <div class="navbar-user" id="navbarUser">
        <span><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?></span>
        <span class="role-badge"><?= htmlspecialchars($user['role_label'] ?: $user['role'], ENT_QUOTES, 'UTF-8') ?></span>
        <a href="/account/change_password.php">Change Password</a>
        <a href="/logout.php">Log Out</a>
    </div>
</div>

<script nonce="<?= \VetBoard\Csp::nonce() ?>">
(function () {
    var toggle = document.getElementById('navbarToggle');
    var menu   = document.getElementById('navbarUser');
    if (!toggle || !menu) return;

    toggle.addEventListener('click', function () {
        var isOpen = menu.classList.toggle('open');
        toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });

    document.addEventListener('click', function (e) {
        if (!menu.classList.contains('open')) return;
        if (menu.contains(e.target) || toggle.contains(e.target)) return;
        menu.classList.remove('open');
        toggle.setAttribute('aria-expanded', 'false');
    });
})();
</script>

<?php if (!empty($useAppSidebar)): ?>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<aside class="app-sidebar" id="appSidebar">
    <div class="app-sidebar-brand"><img src="/assets/img/kvb_logo.png" alt="KVB"></div>

    <div class="app-sidebar-profile-wrap app-profile-top">
        <div class="app-profile-card">
            <span class="avatar"><?php
                $__n = preg_replace('/^(Mr|Mrs|Ms|Miss|Dr|Prof|Eng|Rev)\.?\s+/i', '', trim($user['name']));
                $__p = array_filter(explode(' ', $__n));
                echo htmlspecialchars(implode('', array_map(fn($x) => strtoupper($x[0]), array_slice($__p, 0, 2))) ?: '?', ENT_QUOTES, 'UTF-8');
            ?></span>
            <span class="app-profile-text">
                <span class="name"><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?></span>
                <span class="role"><?= htmlspecialchars($user['role_label'] ?: $user['role'], ENT_QUOTES, 'UTF-8') ?></span>
            </span>
        </div>
        <div class="app-profile-links">
            <a href="/account/change_password.php">Change password</a>
            <a href="/logout.php" class="logout">Log out</a>
        </div>
    </div>

    <div class="app-sidebar-body">
        <?php if (!empty($sidebarActionGroups)): ?>
        <details class="app-sidebar-actions" open>
            <summary>Quick Actions <span class="chev" aria-hidden="true"></span></summary>
            <?php foreach ($sidebarActionGroups as $groupLabel => $groupActions): ?>
                <?php if (empty($groupActions)) { continue; } ?>
                <details class="app-sidebar-group">
                    <summary><?= htmlspecialchars($groupLabel, ENT_QUOTES, 'UTF-8') ?> <span class="chev" aria-hidden="true"></span></summary>
                    <?php foreach ($groupActions as $a): ?>
                        <a href="<?= htmlspecialchars($a['url'], ENT_QUOTES, 'UTF-8') ?>" class="app-action-row">
                            <span class="badge"><?= $a['icon'] ?></span>
                            <span>
                                <span class="title"><?= htmlspecialchars($a['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                <span class="desc"><?= htmlspecialchars($a['desc'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </details>
            <?php endforeach; ?>
        </details>
        <?php endif; ?>
    </div>

</aside>
<script nonce="<?= \VetBoard\Csp::nonce() ?>">
(function () {
    var toggle   = document.getElementById('sidebarToggle');
    var sidebar  = document.getElementById('appSidebar');
    var backdrop = document.getElementById('sidebarBackdrop');
    if (!toggle || !sidebar) return;

    function closeSidebar() {
        sidebar.classList.remove('open');
        if (backdrop) backdrop.classList.remove('open');
        document.body.classList.remove('sidebar-open');
        toggle.setAttribute('aria-expanded', 'false');
    }

    function openSidebar() {
        sidebar.classList.add('open');
        if (backdrop) backdrop.classList.add('open');
        document.body.classList.add('sidebar-open');
        toggle.setAttribute('aria-expanded', 'true');
    }

    toggle.addEventListener('click', function () {
        sidebar.classList.contains('open') ? closeSidebar() : openSidebar();
    });

    if (backdrop) backdrop.addEventListener('click', closeSidebar);

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeSidebar();
    });
})();
</script>
<?php endif; ?>

<?php if (!empty($breadcrumbs)): ?>
<div class="<?= !empty($useAppSidebar) ? 'sidebar-breadcrumb' : 'page-body-outer' ?>">
    <div class="breadcrumb">
        <?php foreach ($breadcrumbs as $i => $crumb): ?>
            <?php if ($i > 0): ?><span class="crumb-sep" aria-hidden="true">/</span><?php endif; ?>
            <?php if (!empty($crumb['url'])): ?>
                <a href="<?= htmlspecialchars($crumb['url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($crumb['label'], ENT_QUOTES, 'UTF-8') ?></a>
            <?php else: ?>
                <?= htmlspecialchars($crumb['label'], ENT_QUOTES, 'UTF-8') ?>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
