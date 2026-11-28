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
    <p>Tudo o que você fizer aqui (configurações, títulos, players, temas…) fica só nesta cópia. O público não vê e o site principal não é afetado. Se algo quebrar, o erro aparece com detalhes na tela, só para você.</p>
    <ul class="st-facts">
      <li><b>Código atualizado em:</b> <?= e(date('d/m/Y H:i', staging_code_time())) ?></li>
      <li><b>Versão:</b> <?= e(PM_VERSION) ?></li>
      <li><b>Banco de dados:</b> separado do principal</li>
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
    <p class="muted">O ambiente de teste é um segundo site (ex.: <b>teste.pipocamax.im</b>) com o código e o banco de dados separados. Só administradores entram, o Google não vê e não tem anúncios. As atualizações vão primeiro para lá; se quebrar algo, o site principal não cai.</p>
    <form method="post" class="st-url">
      <?= csrf_field() ?>
      <label class="field"><span>Endereço do ambiente de teste</span>
        <input type="text" name="staging_url" value="<?= e($stUrl) ?>" placeholder="https://teste.pipocamax.im"></label>
      <button class="btn btn-red"><?= icon('check') ?> Salvar</button>
      <?php if ($stUrl): ?><a class="btn" href="<?= e($stUrl) ?>/admin/teste.php" target="_blank" rel="noopener"><?= icon('external') ?> Abrir o ambiente de teste</a><?php endif; ?>
    </form>
  </div>

  <div class="panel">
    <h3 class="sub-title">Como funciona no dia a dia</h3>
    <ol class="st-flow">
      <li><b>Você pede uma mudança</b> ao Claude.</li>
      <li><b>Ela vai primeiro para o teste</b> (ramo <code>teste</code> do GitHub → teste.pipocamax.im).</li>
      <li><b>Você confere</b> no ambiente de teste, no computador e no celular.</li>
      <li><b>Deu certo?</b> Diga “pode publicar” e ela vai para o site principal. <b>Deu errado?</b> Só você viu; o principal segue normal.</li>
    </ol>
  </div>

  <div class="panel">
    <h3 class="sub-title">Montar o ambiente de teste na Hostinger (uma vez só)</h3>
    <ol class="st-steps">
      <li><b>Criar o subdomínio:</b> hPanel › Domínios › <i>Subdomínios</i> › crie <code>teste</code> (fica teste.pipocamax.im). Anote a pasta que a Hostinger criar.</li>
      <li><b>Ligar o SSL:</b> hPanel › Segurança › <i>SSL</i> › instale para teste.pipocamax.im.</li>
      <li><b>Criar um banco novo:</b> hPanel › Bancos de dados › <i>Gerenciamento</i> › crie um banco (ex.: <code>pmteste</code>) com usuário e senha. Anote os três.</li>
      <li><b>Copiar os dados:</b> abra o phpMyAdmin do banco <b>principal</b> › <i>Exportar</i> › Executar (baixa um .sql). Depois abra o phpMyAdmin do banco <b>novo</b> › <i>Importar</i> › escolha esse arquivo.</li>
      <li><b>Ligar o GitHub:</b> hPanel › Avançado › <i>Git</i> › repositório <code>envisionxgroupdev/PipocaMax2.0</code>, ramo <code>teste</code>, pasta do subdomínio. Ative a implantação automática (webhook), igual ao site principal.</li>
      <li><b>Criar o config.php da cópia:</b> no Gerenciador de Arquivos, copie o <code>config.php</code> do site principal para a pasta do subdomínio. Edite a cópia: troque <code>name</code>, <code>user</code> e <code>pass</code> pelos do banco novo e adicione a linha abaixo, logo depois de <code>'debug' => false,</code>:
        <pre class="st-code">'staging' => true,</pre>
        <span class="muted small">Essa linha é o que faz a cópia virar ambiente de teste. Nunca coloque ela no config.php do site principal.</span></li>
      <li><b>Pronto:</b> abra teste.pipocamax.im, entre com sua conta de admin e veja a faixa laranja <b>AMBIENTE DE TESTE</b> no topo. Salve o endereço aqui em cima.</li>
    </ol>
    <p class="muted small">Quer os dados do teste iguais aos do principal de novo (títulos novos etc.)? Repita o passo 4 quando quiser.</p>
  </div>
<?php endif; ?>
<?php admin_footer(); ?>
