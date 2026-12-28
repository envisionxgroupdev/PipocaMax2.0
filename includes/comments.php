<?php
/**
 * Sistema nativo de comentários em filmes, séries e animes.
 * - Somente usuários logados comentam, curtem, respondem (1 nível) e denunciam.
 * - Proteções: CSRF, rate-limit por usuário/IP, bloqueio opcional de links e marcação de spoiler.
 */

function comments_enabled(): bool
{
    return setting('comments_on', '1') === '1';
}

function comments_admin_seen_id(): int
{
    return max(0, (int)setting('comments_admin_seen_id', '0'));
}

function comments_mark_admin_seen(): void
{
    try {
        $maxId = (int)q_val('SELECT COALESCE(MAX(id), 0) FROM comments');
        if ($maxId > comments_admin_seen_id()) {
            set_setting('comments_admin_seen_id', (string)$maxId);
        }
    } catch (Throwable $e) {
    }
}

function comments_pending_count(): int
{
    try {
        $seenId = comments_admin_seen_id();
        return (int)q_val(
            "SELECT COUNT(*)
             FROM comments c
             JOIN users u ON u.id = c.user_id
             WHERE c.status = 'pending'
                OR (c.status = 'visible' AND c.reports_count > 0)
                OR (c.id > ? AND c.status <> 'hidden' AND u.role <> 'admin')",
            [$seenId]
        );
    } catch (Throwable $e) {
        return 0;
    }
}

function comment_time_ago(string $datetime): string
{
    $ts = strtotime($datetime);
    if (!$ts) return '';
    $diff = max(0, time() - $ts);
    if ($diff < 60) return 'agora';
    if ($diff < 3600) return 'há ' . (int)floor($diff / 60) . ' min';
    if ($diff < 86400) return 'há ' . (int)floor($diff / 3600) . ' h';
    if ($diff < 2592000) return 'há ' . (int)floor($diff / 86400) . ' d';
    return date('d/m/Y', $ts);
}

function comment_format_item(array $r, ?array $viewer, bool $liked, array $replies = []): array
{
    $vid = $viewer ? (int)$viewer['id'] : 0;
    $isAdm = $viewer && ($viewer['role'] ?? '') === 'admin';
    $name = trim((string)($r['author_name'] ?? 'Usuário')) ?: 'Usuário';
    return [
        'id' => (int)$r['id'],
        'parent_id' => $r['parent_id'] ? (int)$r['parent_id'] : null,
        'episode_label' => $r['episode_label'] ?: null,
        'body' => (string)$r['body'],
        'is_spoiler' => (int)$r['is_spoiler'] === 1,
        'status' => (string)$r['status'],
        'likes' => (int)$r['likes_count'],
        'liked' => $liked,
        'can_delete' => $isAdm || ($vid > 0 && (int)$r['user_id'] === $vid),
        'author_name' => $name,
        'author_initial' => mb_strtoupper(mb_substr($name, 0, 1)),
        'author_color' => (string)($r['author_color'] ?: '#e50914'),
        'author_admin' => ($r['author_role'] ?? '') === 'admin',
        'time_ago' => comment_time_ago((string)$r['created_at']),
        'replies' => $replies,
    ];
}

function comments_fetch(int $contentId, ?array $viewer, string $sort = 'recent', int $offset = 0, int $limit = 10): array
{
    $vid = $viewer ? (int)$viewer['id'] : 0;
    $limit = max(1, min(30, $limit));
    $offset = max(0, $offset);
    $order = $sort === 'likes' ? 'c.likes_count DESC, c.id DESC' : 'c.id DESC';

    $whereVis = $vid > 0
        ? "(c.status = 'visible' OR (c.status = 'pending' AND c.user_id = ?))"
        : "c.status = 'visible'";
    $baseParams = $vid > 0 ? [$contentId, $vid] : [$contentId];

    $total = (int)q_val("SELECT COUNT(*) FROM comments c WHERE c.content_id = ? AND c.parent_id IS NULL AND $whereVis", $baseParams);
    $roots = q_all(
        "SELECT c.*, u.name AS author_name, u.avatar_color AS author_color, u.role AS author_role
         FROM comments c
         JOIN users u ON u.id = c.user_id
         WHERE c.content_id = ? AND c.parent_id IS NULL AND $whereVis
         ORDER BY $order
         LIMIT " . ($limit + 1) . " OFFSET $offset",
        $baseParams
    );

    $hasMore = count($roots) > $limit;
    if ($hasMore) array_pop($roots);
    if (!$roots) return ['total' => $total, 'has_more' => false, 'items' => []];

    $rootIds = array_map(fn($r) => (int)$r['id'], $roots);
    $ph = implode(',', array_fill(0, count($rootIds), '?'));
    $repParams = array_merge($rootIds, $vid > 0 ? [$vid] : []);
    $repRows = q_all(
        "SELECT c.*, u.name AS author_name, u.avatar_color AS author_color, u.role AS author_role
         FROM comments c
         JOIN users u ON u.id = c.user_id
         WHERE c.parent_id IN ($ph) AND $whereVis
         ORDER BY c.id ASC",
        $repParams
    );

    $allIds = array_merge($rootIds, array_map(fn($r) => (int)$r['id'], $repRows));
    $likedMap = [];
    if ($vid > 0 && $allIds) {
        $lph = implode(',', array_fill(0, count($allIds), '?'));
        foreach (q_all("SELECT comment_id FROM comment_likes WHERE user_id = ? AND comment_id IN ($lph)", array_merge([$vid], $allIds)) as $lr) {
            $likedMap[(int)$lr['comment_id']] = true;
        }
    }

    $byParent = [];
    foreach ($repRows as $rep) {
        $pid = (int)$rep['parent_id'];
        $byParent[$pid][] = comment_format_item($rep, $viewer, !empty($likedMap[(int)$rep['id']]));
    }

    $items = [];
    foreach ($roots as $root) {
        $rid = (int)$root['id'];
        $items[] = comment_format_item($root, $viewer, !empty($likedMap[$rid]), $byParent[$rid] ?? []);
    }
    return ['total' => $total, 'has_more' => $hasMore, 'items' => $items];
}

function comment_add(array $user, int $contentId, string $body, ?int $parentId = null, ?int $episodeId = null, bool $spoiler = false): array
{
    if (!comments_enabled()) throw new RuntimeException('Os comentários estão desativados no momento.');

    $isAdmin = ($user['role'] ?? '') === 'admin';
    $c = q_one("SELECT id, type, title, slug, status FROM contents WHERE id = ? AND (status = 'published' OR ? = 1)", [$contentId, $isAdmin ? 1 : 0]);
    if (!$c) throw new RuntimeException('Título não encontrado.');

    if (!$isAdmin) {
        $last = (int)($_SESSION['last_comment_at'] ?? 0);
        if (time() - $last < 20 || sec_count('comment', 300) >= 8) {
            throw new RuntimeException('Aguarde alguns segundos antes de enviar outro comentário.');
        }
    }

    $body = str_replace("\r\n", "\n", $body);
    $body = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body));
    $body = preg_replace("/\n{3,}/", "\n\n", $body);
    $len = mb_strlen($body);
    if ($len < 2) throw new RuntimeException('Escreva um comentário um pouco maior.');
    if ($len > 1000) throw new RuntimeException('O comentário pode ter no máximo 1.000 caracteres.');

    if (!$isAdmin && setting('comments_block_links', '1') === '1') {
        if (preg_match('~(?:https?://|www\.|t\.me/|bit\.ly/|[a-z0-9-]+\.(?:com|net|org|io|br|me|tv|lat|im|cafe)\b)~i', $body)) {
            throw new RuntimeException('Links não são permitidos nos comentários.');
        }
    }

    $parentRow = null;
    if ($parentId && $parentId > 0) {
        $parentRow = q_one("SELECT id, content_id, parent_id, user_id FROM comments WHERE id = ? AND status = 'visible'", [$parentId]);
        if (!$parentRow || (int)$parentRow['content_id'] !== $contentId) {
            throw new RuntimeException('Comentário original não encontrado.');
        }
        // Mantém respostas sempre em 1 nível abaixo do comentário principal
        $parentId = $parentRow['parent_id'] ? (int)$parentRow['parent_id'] : (int)$parentRow['id'];
    } else {
        $parentId = null;
    }

    $epLabel = null;
    if ($episodeId && $episodeId > 0) {
        $ep = q_one('SELECT e.id, e.episode_number, s.season_number FROM episodes e JOIN seasons s ON s.id = e.season_id WHERE e.id = ? AND e.content_id = ?', [$episodeId, $contentId]);
        if ($ep) {
            $epLabel = 'T' . (int)$ep['season_number'] . ' • E' . (int)$ep['episode_number'];
        } else {
            $episodeId = null;
        }
    } else {
        $episodeId = null;
    }

    $status = ($isAdmin || setting('comments_moderate', '0') !== '1') ? 'visible' : 'pending';
    q(
        'INSERT INTO comments (content_id, episode_id, episode_label, parent_id, user_id, body, is_spoiler, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$contentId, $episodeId, $epLabel, $parentId, (int)$user['id'], $body, $spoiler ? 1 : 0, $status]
    );
    $newId = (int)db()->lastInsertId();
    $_SESSION['last_comment_at'] = time();
    sec_hit('comment');

    // Notifica o autor do comentário respondido no sininho
    if ($status === 'visible' && $parentRow && (int)$parentRow['user_id'] !== (int)$user['id']) {
        try {
            notif_create([
                'title' => 'Nova resposta ao seu comentário',
                'message' => ($user['name'] ?: 'Alguém') . ' respondeu em ' . $c['title'],
                'link' => content_url($c) . '#comentarios',
                'content_id' => $contentId,
                'audience' => 'users',
                'user_id' => (int)$parentRow['user_id'],
            ]);
        } catch (Throwable $e) {
        }
    }

    $row = q_one(
        'SELECT c.*, u.name AS author_name, u.avatar_color AS author_color, u.role AS author_role FROM comments c JOIN users u ON u.id = c.user_id WHERE c.id = ?',
        [$newId]
    );
    return comment_format_item($row, $user, false, []);
}

function comment_toggle_like(int $userId, int $commentId): array
{
    $c = q_one("SELECT id FROM comments WHERE id = ? AND status = 'visible'", [$commentId]);
    if (!$c) throw new RuntimeException('Comentário não encontrado.');

    $exists = (bool)q_val('SELECT 1 FROM comment_likes WHERE comment_id = ? AND user_id = ?', [$commentId, $userId]);
    if ($exists) {
        q('DELETE FROM comment_likes WHERE comment_id = ? AND user_id = ?', [$commentId, $userId]);
        $liked = false;
    } else {
        q('INSERT IGNORE INTO comment_likes (comment_id, user_id) VALUES (?, ?)', [$commentId, $userId]);
        $liked = true;
    }
    $count = (int)q_val('SELECT COUNT(*) FROM comment_likes WHERE comment_id = ?', [$commentId]);
    q('UPDATE comments SET likes_count = ? WHERE id = ?', [$count, $commentId]);
    return ['liked' => $liked, 'likes' => $count];
}

function comment_delete(array $user, int $commentId): void
{
    $c = q_one('SELECT id, user_id FROM comments WHERE id = ?', [$commentId]);
    if (!$c) throw new RuntimeException('Comentário não encontrado.');
    if (($user['role'] ?? '') !== 'admin' && (int)$c['user_id'] !== (int)$user['id']) {
        throw new RuntimeException('Você não tem permissão para excluir este comentário.');
    }
    q('DELETE FROM comments WHERE id = ? OR parent_id = ?', [$commentId, $commentId]);
}

function comment_report(int $userId, int $commentId, string $reason = ''): void
{
    $c = q_one("SELECT id FROM comments WHERE id = ? AND status = 'visible'", [$commentId]);
    if (!$c) throw new RuntimeException('Comentário não encontrado.');
    $reason = mb_substr(trim($reason), 0, 120) ?: null;
    q('INSERT IGNORE INTO comment_reports (comment_id, user_id, reason) VALUES (?, ?, ?)', [$commentId, $userId, $reason]);
    $count = (int)q_val('SELECT COUNT(*) FROM comment_reports WHERE comment_id = ?', [$commentId]);
    q('UPDATE comments SET reports_count = ? WHERE id = ?', [$count, $commentId]);
}

function comments_render_section(array $content, ?array $user, int $limit = 10): string
{
    if (!comments_enabled()) return '';
    $cid = (int)$content['id'];
    try {
        $data = comments_fetch($cid, $user, 'recent', 0, $limit);
    } catch (Throwable $e) {
        return '';
    }
    $isSeries = $content['type'] !== 'movie';

    ob_start(); ?>
    <section class="container comments-sec" id="comentarios" data-comments data-cid="<?= $cid ?>" data-logged="<?= $user ? '1' : '0' ?>" data-moderate="<?= setting('comments_moderate', '0') === '1' ? '1' : '0' ?>" data-json='<?= e(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)) ?>'>
      <div class="comments-head">
        <div class="comments-title">
          <?= icon('message') ?>
          <h2>Comentários</h2>
          <span class="cmt-total" data-cmt-total><?= (int)$data['total'] ?></span>
        </div>
        <div class="cmt-sorts" role="tablist" aria-label="Ordenar comentários">
          <button type="button" class="cmt-sort active" data-cmt-sort="recent">Mais recentes</button>
          <button type="button" class="cmt-sort" data-cmt-sort="likes">Mais curtidos</button>
        </div>
      </div>

      <?php if ($user): ?>
        <form class="cmt-form" data-cmt-form>
          <span class="cmt-av" style="background:<?= e($user['avatar_color'] ?: '#e50914') ?>"><?= e(mb_strtoupper(mb_substr($user['name'] ?: 'U', 0, 1))) ?></span>
          <div class="cmt-form-in">
            <textarea name="body" rows="2" maxlength="1000" placeholder="O que você achou de <?= e($content['title']) ?>?" required></textarea>
            <div class="cmt-form-bar">
              <div class="cmt-form-opts">
                <label class="cmt-check"><input type="checkbox" name="spoiler" value="1"><span>Contém spoiler</span></label>
                <?php if ($isSeries): ?>
                  <span class="cmt-ep-tag" data-cmt-ep-tag hidden></span>
                <?php endif; ?>
              </div>
              <div class="cmt-form-actions">
                <small class="muted" data-cmt-char>0/1000</small>
                <button type="submit" class="btn btn-red btn-sm"><?= icon('send') ?> Comentar</button>
              </div>
            </div>
          </div>
        </form>
      <?php else: ?>
        <div class="cmt-guest">
          <span>Entre na sua conta para comentar, curtir e responder outros usuários.</span>
          <div class="cmt-guest-btns">
            <a class="btn btn-red btn-sm" href="<?= e(page_url('login')) ?>">Entrar</a>
            <?php if (setting('allow_register') === '1'): ?>
              <a class="btn btn-sm btn-glass" href="<?= e(page_url('cadastro')) ?>">Criar conta</a>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>

      <div class="cmt-list" data-cmt-list></div>
      <div class="cmt-more-wrap" data-cmt-more-wrap hidden>
        <button type="button" class="btn btn-glass" data-cmt-more>Carregar mais comentários</button>
      </div>
    </section>
    <?php
    return (string)ob_get_clean();
}
