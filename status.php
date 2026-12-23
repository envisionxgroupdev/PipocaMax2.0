<?php
require __DIR__ . '/includes/bootstrap.php';

// Página pública de Status de Serviços (acessível mesmo durante manutenção programada)
if (in_str('format') === 'json') {
    json_out(status_collect(false));
}

$data = status_collect(false);
$meta = $data['meta'];
$labels = status_meta_map();
$svcNames = status_service_names();
$tv = $data['tv'];
$recentIncidents = array_values(array_filter($data['incidents'], fn($i) => (int)$i['active'] === 0));

$fmtLat = fn(int $ms): string => $ms <= 0 ? '—' : ($ms >= 100 ? number_format($ms / 1000, 2, '.', '') . 's' : $ms . ' ms');
$latSec = $fmtLat($tv['avg_ms'] > 0 ? (int)$tv['avg_ms'] : (int)$data['db_ms']);

$pageTitle = 'Status dos Serviços';
$metaDescription = 'Monitoramento em tempo real da TV Online, players, catálogo e serviços do ' . site_name() . '.';
$canonical = site_url(page_url('status'));
$active = 'status';
require __DIR__ . '/includes/header.php';
?>
<div class="st-wrap" data-status-page>
  <a class="st-back" href="<?= e(url('')) ?>"><?= icon('arrow-left') ?> Voltar para o início</a>

  <!-- Hero Principal -->
  <section class="st-glass st-hero-card is-<?= e($meta['cls']) ?>">
    <div class="st-hero-left">
      <div class="st-hero-ico is-<?= e($meta['cls']) ?>"><?= icon('activity') ?></div>
      <div>
        <h1 class="st-hero-title" data-st-hero-title><?= e($meta['hero']) ?></h1>
        <p class="st-hero-sub">Monitoramento em tempo real da infraestrutura <?= e(site_name()) ?> (atualiza a cada 30s)</p>
      </div>
    </div>
    <button type="button" class="st-refresh-btn" data-st-refresh>
      <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-2.64-6.36"/><polyline points="21 3 21 9 15 9"/></svg>
      <span>Atualizar</span>
    </button>
  </section>

  <!-- Nota geral opcional do Administrador -->
  <section class="st-notices-wrap" data-st-notices<?= $data['note'] === '' ? ' hidden' : '' ?>>
    <?php if ($data['note'] !== ''): ?>
      <div class="st-glass st-notice-banner is-info">
        <span class="st-pill is-info"><?= icon('info') ?> Aviso</span>
        <p><?= e($data['note']) ?></p>
      </div>
    <?php endif; ?>
  </section>

  <!-- 3 KPIs Principais -->
  <section class="st-kpi-grid">
    <div class="st-glass st-kpi-card">
      <small>Serviços Online</small>
      <b data-st-kpi-online><?= (int)$data['online_services'] ?> / <?= (int)$data['total_services'] ?></b>
    </div>
    <div class="st-glass st-kpi-card">
      <small>Latência Média</small>
      <b class="is-green" data-st-kpi-lat><?= e($latSec) ?></b>
    </div>
    <div class="st-glass st-kpi-card is-wide">
      <small>Disponibilidade</small>
      <b class="is-purple" data-st-kpi-uptime><?= rtrim(rtrim(number_format((float)$data['uptime_pct'], 1, '.', ''), '0'), '.') ?>%</b>
    </div>
  </section>

  <!-- Lista dos 5 Serviços com Aviso Inline e Barras de 7 Dias -->
  <section class="st-glass st-list-card" data-st-services>
    <?php foreach ($data['services'] as $sv):
      $m = $labels[$sv['status']] ?? $labels['operational'];
      $svMs = (int)$sv['latency_ms'];
      $svSec = $fmtLat($svMs);
      $isSlow = $sv['status'] !== 'operational' || $svMs >= 500;
      $bars = $sv['bars'] ?? [];
      $firstDm = $bars ? $bars[0]['dm'] : date('d/m', strtotime('-6 days'));
      $todayDm = $bars ? $bars[count($bars) - 1]['dm'] : date('d/m');
      $inc = $sv['incident'] ?? null;
      $incCls = $inc ? (['degraded' => 'warn', 'outage' => 'bad', 'maintenance' => 'info', 'info' => 'info'][$inc['severity']] ?? 'info') : '';
    ?>
      <article class="st-service-item<?= $inc ? ' has-notice is-' . $incCls : '' ?>">
        <div class="st-service-top">
          <div>
            <h3><?= e($sv['name']) ?></h3>
            <p class="st-service-sub"><span><?= e($sv['group']) ?></span> • <?= e($sv['summary']) ?></p>
          </div>
          <div class="st-service-meta">
            <span class="st-lat <?= $isSlow ? 'is-amber' : 'is-green' ?>">
              <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/></svg>
              <?= e($svSec) ?>
            </span>
            <span class="st-pill is-<?= e($m['cls']) ?>">
              <?= $sv['status'] === 'operational' ? icon('check') : icon('info') ?>
              <?= e($m['label']) ?>
            </span>
          </div>
        </div>
        <?php if ($inc): ?>
          <div class="st-svc-notice is-<?= e($incCls) ?>">
            <div class="st-svc-notice-head">
              <strong><?= e($inc['title']) ?></strong>
              <time><?= date('d/m H:i', strtotime((string)$inc['created_at'])) ?></time>
            </div>
            <p><?= nl2br(e($inc['message'])) ?></p>
          </div>
        <?php endif; ?>
        <?php if ($bars): ?>
          <div class="st-bars-grid">
            <?php foreach ($bars as $b): ?>
              <div class="st-bar-item is-<?= e($b['cls']) ?>" title="<?= e($b['tip']) ?>"></div>
            <?php endforeach; ?>
          </div>
          <div class="st-bars-footer">
            <span><?= e($firstDm) ?></span>
            <span>Últimos 7 dias</span>
            <span>Hoje (<?= e($todayDm) ?>)</span>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </section>

  <!-- Histórico recente de incidentes já resolvidos -->
  <?php if ($recentIncidents): ?>
  <section class="st-glass st-history-card">
    <h3>Últimos avisos resolvidos</h3>
    <div class="st-history-list">
      <?php foreach ($recentIncidents as $inc): ?>
        <div class="st-history-item">
          <div>
            <span class="st-pill is-ok">Resolvido</span>
            <strong><?= e($inc['title']) ?></strong>
            <small>• <?= e($svcNames[$inc['service_key']] ?? 'Sistema') ?></small>
            <p><?= e($inc['message']) ?></p>
          </div>
          <time><?= date('d/m/Y H:i', strtotime((string)($inc['resolved_at'] ?: $inc['created_at']))) ?></time>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <footer class="st-footnote">
    <span><?= icon('shield') ?> Verificação de serviços em tempo real (sem exposição de links ou IPs internos).</span>
    <span>Última checagem: <b data-st-time><?= e($data['checked_time']) ?></b></span>
  </footer>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
