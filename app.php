<?php
require __DIR__ . '/includes/bootstrap.php';

$site = site_name();
$localRel = 'downloads/PipocaMax.apk';
$hasLocalApk = is_file(PM_ROOT . '/' . $localRel);
$adminApk = clean_url((string)setting('app_apk_url'));
if ($adminApk !== '' && strpos($adminApk, '__app_preview') !== false) {
    $adminApk = '';
}
$useAdminUpdate = setting('app_update_on', '0') === '1' && $adminApk !== '';
$apkUrl = $useAdminUpdate ? $adminApk : ($hasLocalApk ? url($localRel) : $adminApk);
$vCode = $useAdminUpdate ? max(1, (int)setting('app_version_code', '1')) : 1;
$vName = $useAdminUpdate ? (trim((string)setting('app_version_name', '1.0.0')) ?: '1.0.0') : '1.0.0';
$notes = $useAdminUpdate ? trim((string)setting('app_release_notes')) : '';
$apkSizeText = '';
if ($hasLocalApk && (!$useAdminUpdate || $apkUrl === url($localRel))) {
    $bytes = (int)filesize(PM_ROOT . '/' . $localRel);
    $apkSizeText = $bytes >= 1048576
        ? number_format($bytes / 1048576, 1, ',', '') . ' MB'
        : max(1, (int)round($bytes / 1024)) . ' KB';
}
$hasApk = $apkUrl !== '';

$pageTitle = 'Baixar App Android Oficial (APK)';
$metaDescription = 'Baixe o aplicativo oficial do ' . $site . ' para Android (.APK). Assista filmes, séries, animes e TV ao vivo em HD direto no celular, grátis e com atualização automática.';
$canonical = site_url(page_url('app'));
$active = 'app';
$jsonLd = [
    [
        '@context' => 'https://schema.org',
        '@type' => 'SoftwareApplication',
        'name' => $site . ' App',
        'operatingSystem' => 'Android 7.0+',
        'applicationCategory' => 'EntertainmentApplication',
        'softwareVersion' => $vName,
        'offers' => [
            '@type' => 'Offer',
            'price' => '0',
            'priceCurrency' => 'BRL',
        ],
        'url' => $canonical,
    ],
];
require __DIR__ . '/includes/header.php';
?>
<div class="container pm-app-page">
  <a class="st-back" href="<?= e(url('')) ?>"><?= icon('arrow-left') ?> Voltar para o início</a>

  <section class="pm-app-hero">
    <div class="pm-app-copy">
      <span class="pm-app-badge"><?= icon('smartphone') ?> APP OFICIAL ANDROID • GRATUITO</span>
      <h1 class="pm-app-title">Assista ao <?= e($site) ?> direto no seu Android</h1>
      <p class="pm-app-sub">
        Tenha filmes, séries completas, animes e TV ao vivo em um aplicativo leve, rápido e feito nas cores do <?= e($site) ?>.
        Sem barra de navegador atrapalhando, com player em tela cheia na horizontal e atualização automática sempre que sair uma novidade.
      </p>

      <div class="pm-app-actions">
        <?php if ($hasApk): ?>
          <a class="btn btn-red pm-app-dl-btn" href="<?= e($apkUrl) ?>" download="PipocaMax-v<?= e($vName) ?>.apk">
            <?= icon('download') ?>
            <span>Baixar APK Oficial (v<?= e($vName) ?>)</span>
          </a>
        <?php else: ?>
          <span class="btn pm-app-dl-disabled" aria-disabled="true">
            <?= icon('download') ?>
            <span>APK em preparação</span>
          </span>
        <?php endif; ?>
        <a class="btn btn-glass" href="#como-instalar"><?= icon('info') ?> Como instalar</a>
      </div>

      <div class="pm-app-meta">
        <span><?= icon('check') ?> Android 7.0 ou superior</span>
        <span><?= icon('shield') ?> Instalação direta (.APK)<?= $apkSizeText !== '' ? ' • ' . e($apkSizeText) : '' ?></span>
        <span><?= icon('star') ?> 100% Gratuito • v<?= e($vName) ?></span>
      </div>

      <?php if (!$hasApk): ?>
        <p class="pm-app-hint">
          O link direto do arquivo <code>.apk</code> ainda não foi publicado pelo administrador. Enquanto isso, você pode
          <a href="<?= e(url('')) ?>">assistir direto pelo navegador</a>.
        </p>
      <?php endif; ?>
    </div>

    <div class="pm-app-visual" aria-hidden="true">
      <div class="pm-phone-glow"></div>
      <div class="pm-phone-mock">
        <div class="pm-phone-notch"></div>
        <div class="pm-phone-screen">
          <div class="pm-phone-bar">
            <span><?= e(date('H:i')) ?></span>
            <span>5G • 100%</span>
          </div>
          <div class="pm-phone-top">
            <span class="pm-phone-brand">
              <svg viewBox="0 0 40 40" width="20" height="20"><path d="M9 17h22l-3 20H12z" fill="#e50914"/><path d="M15 17l1 20M20 17v20M25 17l-1 20" stroke="#fff" stroke-width="1.6" opacity=".9"/><circle cx="13" cy="13" r="5" fill="#fff4d6"/><circle cx="20" cy="9" r="6" fill="#fff"/><circle cx="27" cy="13" r="5" fill="#fff4d6"/></svg>
              <b><?= e(mb_strtoupper($site)) ?></b>
            </span>
            <span class="pm-phone-pill">v<?= e($vName) ?></span>
          </div>
          <div class="pm-phone-card">
            <span class="pm-phone-tag">CATÁLOGO HD</span>
            <strong>Filmes, Séries, Animes &amp; TV</strong>
            <small>Abra com 1 toque na tela inicial do seu celular e assista em tela cheia.</small>
            <div class="pm-phone-cta">▶ Assistir agora</div>
          </div>
          <div class="pm-phone-chips">
            <span>Lançamentos</span>
            <span>Dublado</span>
            <span>Legendado</span>
            <span>Tela Cheia</span>
          </div>
          <div class="pm-phone-nav">
            <span class="is-on">Início</span>
            <span>Filmes</span>
            <span>Séries</span>
            <span>Animes</span>
            <span>TV</span>
          </div>
        </div>
      </div>
    </div>
  </section>

  <?php if ($notes !== ''): ?>
    <section class="pm-app-notes">
      <div class="pm-app-notes-head">
        <span class="seo-pill">NOVIDADES DA VERSÃO v<?= e($vName) ?></span>
      </div>
      <p><?= nl2br(e($notes)) ?></p>
    </section>
  <?php endif; ?>

  <section class="pm-app-features" aria-label="Vantagens do aplicativo">
    <article class="pm-app-feat">
      <div class="pm-app-feat-ico"><?= icon('play') ?></div>
      <h2>Player em Tela Cheia</h2>
      <p>Gira automaticamente para paisagem quando você coloca o vídeo em tela cheia, com reprodução fluida no celular.</p>
    </article>
    <article class="pm-app-feat">
      <div class="pm-app-feat-ico"><?= icon('smartphone') ?></div>
      <h2>Acesso Direto no Celular</h2>
      <p>Ícone próprio do <?= e($site) ?> na tela inicial, sem barras do navegador tomando espaço da sua tela.</p>
    </article>
    <article class="pm-app-feat">
      <div class="pm-app-feat-ico"><?= icon('globe') ?></div>
      <h2>Domínio Sempre Conectado</h2>
      <p>Se o endereço oficial mudar, o app acompanha o redirecionamento e salva automaticamente a rota certa.</p>
    </article>
    <article class="pm-app-feat">
      <div class="pm-app-feat-ico"><?= icon('download') ?></div>
      <h2>Auto-Update Integrado</h2>
      <p>Quando sair uma nova versão, o aplicativo avisa e baixa a atualização diretamente por dentro do app.</p>
    </article>
  </section>

  <section class="pm-app-steps" id="como-instalar">
    <div class="pm-app-sec-head">
      <span class="seo-pill">PASSO A PASSO</span>
      <h2>Como instalar o APK no seu Android</h2>
      <p>Leva menos de 1 minuto e funciona em qualquer celular ou tablet Android 7.0 ou superior.</p>
    </div>
    <div class="pm-app-steps-grid">
      <div class="pm-app-step">
        <span class="pm-app-num">1</span>
        <h3>Baixe o arquivo APK</h3>
        <p>Toque no botão <b>Baixar APK Oficial</b> no topo desta página e aguarde o download concluir na barra de notificações.</p>
      </div>
      <div class="pm-app-step">
        <span class="pm-app-num">2</span>
        <h3>Permita a instalação</h3>
        <p>Abra o arquivo baixado. Se o Android exibir um aviso de segurança, toque em <b>Configurações</b> e ative <b>Permitir desta fonte</b>.</p>
      </div>
      <div class="pm-app-step">
        <span class="pm-app-num">3</span>
        <h3>Instale e aproveite</h3>
        <p>Confirme tocando em <b>Instalar</b>. Em poucos segundos o ícone do <?= e($site) ?> estará pronto no seu aparelho.</p>
      </div>
    </div>
  </section>

  <div class="seo-wrap">
    <section class="seo-box-public">
      <span class="seo-pill">PIPOCA MAX • ANDROID APK</span>
      <h2>Aplicativo <?= e($site) ?> para Assistir Filmes, Séries e Animes no Celular</h2>
      <p>Faça o download seguro do aplicativo oficial do <strong><?= e($site) ?></strong> para Android e acompanhe lançamentos, filmes em HD, séries completas, animes e TV ao vivo onde estiver.</p>
      <div class="seo-chips">
        <a href="<?= e(url('')) ?>">Início</a>
        <a href="<?= e(page_url('filmes')) ?>">Filmes HD</a>
        <a href="<?= e(page_url('series')) ?>">Séries Completas</a>
        <a href="<?= e(page_url('animes')) ?>">Animes</a>
        <a href="<?= e(page_url('tv')) ?>">TV Ao Vivo</a>
        <a href="<?= e(page_url('status')) ?>">Status dos Serviços</a>
      </div>
    </section>
  </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
