<?php
require __DIR__ . '/_init.php';

if (is_post() && !is_staging()) {
    csrf_check();
    $u = trim(in_str('staging_url'));
    if ($u !== '' && !preg_match('~^https?://[a-z0-9.-]+\.[a-z]{2,}(/.*)?$~i', $u)) {
        flash('error', 'Endereço inválido. Exemplo: https://teste.pipocamax.im');
    } else {
        set_setting('staging_url', rtrim($u, '/'));
        flash('success', 'Salvo.');
    }
    redirect('admin/teste.php');
}

$stUrl = (string)setting('staging_url', '');
admin_header('Ambiente de teste', 'teste');
?>
<?php if (is_staging()): ?>
  <div class="panel st-here">
    <span class="st-tag">AMBIENTE DE TESTE</span>
    <h2>Você está na cópia de testes</h2>
    <p><?= PM_STAGING_SHARED ? 'As configurações que você mudar aqui (temas, SEO, avisos…) ficam só nesta cópia. Títulos, players e usuários ficam travados aqui para proteger o site principal.' : 'Tudo o que você fizer aqui (configurações, títulos, players, temas…) fica só nesta cópia.' ?> O público não vê e o site principal não é afetado. Se algo quebrar, o erro aparece com detalhes na tela, só para você.</p>
    <ul class="st-facts">
      <li><b>Código atualizado em:</b> <?= e(date('d/m/Y H:i', staging_code_time())) ?></li>
      <li><b>Versão:</b> <?= e(PM_VERSION) ?></li>
      <li><b>Banco de dados:</b> <?= PM_STAGING_SHARED ? 'o mesmo do site principal, só leitura (configurações mudadas aqui ficam só aqui)' : 'separado do principal' ?></li>
      <li><b>Google:</b> bloqueado (não aparece na busca)</li>
      <li><b>Anúncios e Analytics:</b> desligados aqui</li>
    </ul>
    <?php if ($live = staging_live_url()): ?><a class="btn" href="<?= e($live) ?>" target="_blank" rel="noopener"><?= icon('external') ?> Abrir o site principal</a><?php endif; ?>
  </div>
  <div class="panel">
    <h3 class="sub-title">Deu certo? Mande para o site principal</h3>
    <p class="muted">As atualizações de código chegam aqui primeiro (ramo <code>teste</code> do GitHub). Testou e está tudo certo? É só pedir ao Claude: <b>“pode publicar no site principal”</b>. Se algo deu errado, peça a correção: o site principal continua como estava.</p>
    <p class="muted small">Mudanças que você faz no painel daqui (configurações, títulos) não vão sozinhas para o principal: faça de novo lá, depois de testar aqui.</p>
  </div>
<?php else: ?>
  <div class="panel">
    <h2 class="st-h">Uma cópia do site só para você testar</h2>
    <p class="muted">O ambiente de teste é uma cópia do site em <b>pipocamax.im/teste</b>. Só administradores entram, o Google não vê e não tem anúncios. As atualizações de código vão primeiro para lá; se quebrar algo, o site principal não cai.</p>
    <form method="post" class="st-url">
      <?= csrf_field() ?>
      <label class="field"><span>Endereço do ambiente de teste</span>
        <input type="text" name="staging_url" value="<?= e($stUrl) ?>" placeholder="https://pipocamax.im/teste"></label>
      <button class="btn btn-red"><?= icon('check') ?> Salvar</button>
      <?php if ($stUrl): ?><a class="btn" href="<?= e($stUrl) ?>/admin/teste.php" target="_blank" rel="noopener"><?= icon('external') ?> Abrir o ambiente de teste</a><?php endif; ?>
    </form>
  </div>

  <div class="panel">
    <h3 class="sub-title">Como funciona no dia a dia</h3>
    <ol class="st-flow">
      <li><b>Você pede uma mudança</b> ao Claude.</li>
      <li><b>Ela vai primeiro para o teste</b> (ramo <code>teste</code> do GitHub → pipocamax.im/teste).</li>
      <li><b>Você confere</b> no ambiente de teste, no computador e no celular.</li>
      <li><b>Deu certo?</b> Diga “pode publicar” e ela vai para o site principal. <b>Deu errado?</b> Só você viu; o principal segue normal.</li>
    </ol>
  </div>

  <div class="panel">
    <h3 class="sub-title">Montar o ambiente de teste na Hostinger (uma vez só, uns 5 minutos)</h3>
    <p class="muted small">Sem banco de dados novo e sem subdomínio: a cópia fica numa pasta do próprio site (<b>pipocamax.im/teste</b>) e lê o mesmo banco.</p>
    <ol class="st-steps">
      <li><b>Ligar o GitHub na pasta teste:</b> hPanel › Avançado › <i>Git</i> › em “Criar um novo repositório”: repositório <code>https://github.com/envisionxgroupdev/PipocaMax2.0</code>, ramo <code>teste</code>, diretório <code>teste</code>. Clique em Criar e depois em <i>Implantar</i>. Ative a implantação automática (webhook), igual ao site principal.</li>
      <li><b>Criar o config.php da cópia:</b> no Gerenciador de Arquivos, copie o <code>config.php</code> do site (pasta <code>public_html</code>) para dentro de <code>public_html/teste</code>. Edite a cópia e mude só duas coisas:
        <pre class="st-code">'base_url' => '/teste',
'staging' => true,</pre>
        <span class="muted small">Troque a linha do <code>base_url</code> que já existe e cole a do <code>staging</code> logo abaixo de <code>'debug' => false,</code>. Os dados do banco ficam iguais. Nunca coloque o <code>staging</code> no config.php do site principal.</span></li>
      <li><b>Pronto:</b> abra <b>pipocamax.im/teste</b>, entre com sua conta de admin e veja a faixa laranja <b>AMBIENTE DE TESTE</b>. Salve o endereço aqui em cima.</li>
    </ol>
  </div>

  <div class="panel">
    <h3 class="sub-title">O que dá para fazer no teste</h3>
    <ul class="st-facts">
      <li>✅ Ver as atualizações de código (visual, páginas novas, correções) antes de irem para o público</li>
      <li>✅ Mexer nas configurações (temas, SEO, players, avisos, Telegram…): ficam só no teste</li>
      <li>✅ Se der erro, aparece só para você; o site principal continua no ar</li>
      <li>🔒 Títulos, episódios, players cadastrados, usuários e pedidos ficam travados no teste, porque o banco é o mesmo do site principal. Isso se mexe no painel do principal.</li>
    </ul>
  </div>
<?php endif; ?>
<?php admin_footer(); ?>
