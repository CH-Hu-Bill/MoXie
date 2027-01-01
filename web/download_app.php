<?php
/**
 * ============================================================
 * 下载 APP 页面
 * ============================================================
 *
 * 2.6.4：按 ABI 展示两个安装包：
 *   - arm64-v8a（推荐，大多数手机）
 *   - armeabi-v7a（兼容较旧的 32 位手机）
 * 每个架构优先提供管理员在后台上传的本地 APK（web/apk/listenwrite-*.apk）；
 * 该架构尚未上传时自动回退到 GitHub apk-latest 的对应安装包，并标注来源。
 * 页面公开可访问（无需班级口令）。
 * ============================================================
 */
require_once 'inc/db.php';
require_once 'inc/version.php';
require_once 'inc/app_apk.php';

$versionData = Database::read('app_versions.json');
if (!is_array($versionData)) $versionData = ['latest' => LW_MIN_APP_VERSION, 'history' => []];
$latest = trim((string)($versionData['latest'] ?? ''));
if ($latest === '') $latest = LW_MIN_APP_VERSION;
$history = array_reverse(is_array($versionData['history'] ?? null) ? $versionData['history'] : []);

$defs = appApkAbis();
$variants = appApkResolve($versionData, __DIR__ . '/apk');
$latestNotes = appApkLatestNotes($versionData);
if ($latestNotes === '') {
    foreach ($variants as $variant) {
        if (($variant['source'] ?? '') === 'local' && !empty($variant['notes'])) {
            $latestNotes = (string)$variant['notes'];
            break;
        }
    }
}
$localCount = 0;
foreach ($variants as $variant) {
    if (($variant['source'] ?? '') === 'local') $localCount++;
}
$releasesUrl = appApkGithubReleasesUrl();
$releaseUrl = appApkGithubReleaseUrl();

$pageTitle = '下载 APP';
require 'inc/head.php';
?>
<style>
.dl-page { min-height:100vh; display:flex; align-items:center; justify-content:center; padding:24px 16px; }
.dl-wrap { width:100%; max-width:880px; }
.dl-card { text-align:center; padding:30px 26px; }
.dl-title { font-family:var(--font-heading); font-size:30px; color:var(--pencil); margin-bottom:6px; }
.dl-sub { font-size:16px; color:var(--pencil); opacity:.65; margin-bottom:20px; }
.dl-release { background:var(--post-it); border:2px solid var(--pencil); border-radius:var(--wobbly-sm); padding:16px; margin-bottom:18px; }
.dl-ver { font-family:var(--font-heading); font-size:20px; color:var(--pencil); }
.dl-ver .ver-num { color:var(--red); }
.dl-notes { margin-top:8px; text-align:left; border-top:1.5px dashed var(--pencil); padding-top:8px; font-size:15px; line-height:1.75; word-break:break-word; }
.dl-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:14px; margin-bottom:14px; }
@media (max-width: 620px) {
    .dl-card { padding:24px 16px; }
    .dl-grid { grid-template-columns:1fr; }
}
.dl-abi { text-align:left; display:flex; flex-direction:column; gap:10px; background:var(--white); border:2px solid var(--pencil); border-radius:var(--wobbly-sm); box-shadow:var(--shadow-sm); padding:16px; min-width:0; }
.dl-abi.is-primary { background:var(--post-it); }
.dl-abi-head { display:flex; align-items:flex-start; justify-content:space-between; gap:8px; flex-wrap:wrap; }
.dl-abi-title { font-family:var(--font-heading); font-size:19px; color:var(--pencil); display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
.dl-badge { font-size:12px; padding:1px 8px; border-radius:999px; border:1.5px solid var(--pencil); background:var(--paper); color:var(--pencil); font-family:var(--font-body); white-space:nowrap; }
.dl-badge.is-rec { background:#e8f6ea; border-color:#2d7a46; color:#256b3c; font-weight:700; }
.dl-badge.is-old { background:#fff6d8; border-color:#b8860b; color:#8a6508; }
.dl-abi-desc { font-size:14px; color:#8a8378; margin-top:3px; line-height:1.6; }
.dl-source { font-size:12px; padding:2px 8px; border-radius:999px; border:1.5px solid var(--old-paper); background:var(--paper); color:#8a8378; white-space:nowrap; }
.dl-source.is-local { background:#e8f6ea; border-color:#2d7a46; color:#256b3c; font-weight:700; }
.dl-source.is-github { background:#f2ede7; color:#7d766c; }
.dl-abi-meta { display:flex; flex-wrap:wrap; gap:4px 12px; font-size:13.5px; color:var(--pencil); line-height:1.7; word-break:break-word; }
.dl-abi-meta b { font-weight:700; }
.dl-abi-tip { font-size:12.5px; color:#8a6508; line-height:1.6; }
.dl-btn { display:flex; align-items:center; justify-content:center; gap:7px; width:100%; box-sizing:border-box; padding:12px 16px; font-size:17px; text-decoration:none; margin-top:auto; }
.dl-foot { font-size:14px; color:var(--pencil); opacity:.75; line-height:1.75; margin-bottom:12px; }
.dl-foot code { background:var(--old-paper); padding:1px 6px; border-radius:var(--wobbly-sm); }
</style>
</head>
<body>
<div class="dl-page">
    <div class="dl-wrap">
        <div class="card dl-card">
            <h1 class="dl-title"><?php echo lwIcon('phone', 26); ?> ListenWrite APP</h1>
            <p class="dl-sub">安卓版 · 与网页端共用同一账号数据</p>

            <div class="dl-release">
                <div class="dl-ver">最新版本 <span class="ver-num">v<?php echo htmlspecialchars($latest); ?></span></div>
                <?php if ($latestNotes !== ''): ?>
                <div class="dl-notes">
                    <div style="font-weight:700;margin-bottom:2px;">本次更新：</div>
                    <?php echo nl2br(htmlspecialchars($latestNotes)); ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="dl-grid">
                <?php foreach ($defs as $abi => $def):
                    $v = $variants[$abi] ?? null;
                    if (!is_array($v)) continue;
                    $isLocal = ($v['source'] ?? '') === 'local';
                    $isLegacy = $isLocal && !empty($v['legacy']);
                    $sourceLabel = $isLocal ? ($isLegacy ? '管理员上传 · 旧版' : '管理员上传') : 'GitHub 最新';
                    $verText = trim((string)($v['version'] ?? ''));
                    if ($verText === '') $verText = $latest;
                    $btnClass = $abi === 'arm64-v8a' ? 'btn-primary' : 'btn-secondary';
                ?>
                <div class="dl-abi<?php echo $abi === 'arm64-v8a' ? ' is-primary' : ''; ?>" data-abi="<?php echo htmlspecialchars($abi, ENT_QUOTES, 'UTF-8'); ?>" data-source="<?php echo $isLocal ? 'local' : 'github'; ?>">
                    <div class="dl-abi-head">
                        <div>
                            <div class="dl-abi-title">
                                <?php echo lwIcon('phone', 18); ?> <?php echo htmlspecialchars($def['title']); ?>
                                <span class="dl-badge <?php echo htmlspecialchars($def['badge_class']); ?>"><?php echo htmlspecialchars($def['badge']); ?></span>
                            </div>
                            <div class="dl-abi-desc"><?php echo htmlspecialchars($def['desc']); ?></div>
                        </div>
                        <span class="dl-source <?php echo $isLocal ? 'is-local' : 'is-github'; ?>"><?php echo htmlspecialchars($sourceLabel); ?></span>
                    </div>
                    <div class="dl-abi-meta">
                        <span>版本 <b>v<?php echo htmlspecialchars($verText); ?></b></span>
                        <?php if ($isLocal): ?>
                        <span>大小 <b><?php echo htmlspecialchars((string)$v['size_human']); ?></b></span>
                        <span>上传时间 <b><?php echo htmlspecialchars((string)$v['uploaded_at']); ?></b></span>
                        <?php else: ?>
                        <span>由 GitHub Actions 构建提供</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($isLegacy): ?>
                    <div class="dl-abi-tip">该包由管理员旧版单文件上传自动迁移而来。</div>
                    <?php endif; ?>
                    <?php if ($isLocal): ?>
                    <a class="btn <?php echo $btnClass; ?> dl-btn"
                       href="<?php echo htmlspecialchars((string)$v['url'], ENT_QUOTES, 'UTF-8'); ?>"
                       download="<?php echo htmlspecialchars((string)$v['download_name'], ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo lwIcon('download', 17); ?> 下载 <?php echo htmlspecialchars($def['short']); ?>
                    </a>
                    <?php else: ?>
                    <a class="btn <?php echo $btnClass; ?> dl-btn"
                       href="<?php echo htmlspecialchars((string)$v['url'], ENT_QUOTES, 'UTF-8'); ?>"
                       target="_blank" rel="noopener">
                        <?php echo lwIcon('download', 17); ?> 下载 <?php echo htmlspecialchars($def['short']); ?>
                    </a>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="dl-foot">
                <?php if ($localCount > 0): ?>
                标有「管理员上传」的安装包由本站管理员上传，点击后会直接下载本地文件<?php echo $localCount < count($defs) ? '；标有「GitHub 最新」的架构尚未由管理员上传，使用 GitHub Actions 构建的包' : ''; ?>。<br>
                <?php else: ?>
                当前安装包由 GitHub Actions 构建并发布在 GitHub Releases；管理员在后台按架构上传后，这里会自动改用管理员上传的包。<br>
                <?php endif; ?>
                大多数手机选 <b>arm64 版</b>；较旧的 32 位手机选 <b>armeabi-v7a 版</b>。<br>
                更多版本见
                <a href="<?php echo htmlspecialchars($releasesUrl, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" style="color:var(--blue);text-decoration:underline;">GitHub Releases</a>
                （最新指针 <code>apk-latest</code>）。
            </div>
            <a href="<?php echo htmlspecialchars($releaseUrl, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener"
               class="btn btn-sm" style="text-decoration:none;display:inline-block;">查看 GitHub Release</a>

            <?php if (!empty($history)): ?>
                <div style="text-align:left;margin-top:26px;">
                    <div style="font-family:var(--font-heading);font-size:17px;color:var(--pencil);margin-bottom:10px;border-bottom:2px solid var(--old-paper);padding-bottom:8px;">版本记录</div>
                    <div style="max-height:260px;overflow-y:auto;font-size:14px;color:var(--pencil);line-height:1.7;">
                        <?php foreach ($history as $row): ?>
                            <div style="padding:8px 4px;border-bottom:1.5px solid var(--old-paper);">
                                <span style="font-family:var(--font-heading);font-weight:700;">v<?php echo htmlspecialchars((string)($row['version'] ?? '')); ?></span>
                                <span style="opacity:0.5;margin-left:6px;"><?php echo htmlspecialchars((string)($row['date'] ?? '')); ?></span>
                                <?php if (!empty($row['notes'])): ?>
                                    <div style="opacity:0.75;margin-top:2px;"><?php echo htmlspecialchars((string)$row['notes']); ?></div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div style="margin-top:24px;">
                <a href="index.php" style="font-size:15px;color:var(--blue);text-decoration:none;">← 返回</a>
            </div>
        </div>
    </div>
</div>
</body>
</html>
