<?php
// =====================================================
// API REST — Painel Tucanet v3
// Endpoints: ?action=login|logout|me|clients.list|clients.save|clients.delete|
//            clients.notas|produtos.list|produtos.save|produtos.delete|
//            subcategorias.save|subcategorias.delete|password.change
// =====================================================

declare(strict_types=1);

$cfg = require __DIR__ . '/config.php';

// ---- CORS ----
$origin = $cfg['cors_origin'] ?? '*';
header('Access-Control-Allow-Origin: ' . $origin);
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

header('Content-Type: application/json; charset=utf-8');

// ---- Sessão ----
// Worker não usa sessão — pula session_start para evitar lock que mata o processo
if (($_GET['action'] ?? '') !== 'whatsapp.job.worker') {
    session_name($cfg['session_name'] ?? 'TUCANET_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require __DIR__ . '/db.php';

// ---- Helpers ----
function json_body(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}
function ok($data = [], int $code = 200): void {
    http_response_code($code);
    echo json_encode(['ok' => true] + (is_array($data) ? $data : ['data' => $data]));
    exit;
}
function fail(string $msg, int $code = 400, array $extra = []): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg] + $extra);
    exit;
}
function require_auth(): array {
    if (empty($_SESSION['admin_id'])) fail('Não autenticado', 401);
    return ['id' => $_SESSION['admin_id'], 'usuario' => $_SESSION['admin_user'] ?? ''];
}
function log_action(int $adminId, string $acao, ?string $desc = null): void {
    try {
        $stmt = db()->prepare("INSERT INTO logs (admin_id, acao, descricao) VALUES (?, ?, ?)");
        $stmt->execute([$adminId, $acao, $desc]);
    } catch (Throwable $e) { /* silencia log */ }
}

/**
 * Normaliza um número de telefone para o formato internacional aceito pela API.
 * Exemplos aceitos:
 * - 6281068601
 * - 556281068601
 * - (62)81068601
 * - 62 8106 8601
 * - ++556281068601
 */
function normalize_phone(string $phone): string {
    $digits = preg_replace('/\D+/', '', $phone);
    if (!$digits) return '';

    // Remove prefixo internacional "00" e zeros sobrando no começo.
    while (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    }
    $digits = ltrim($digits, '0');
    if ($digits === '') return '';

    // Números brasileiros sem DDI recebem o 55 automaticamente.
    if (!str_starts_with($digits, '55') && strlen($digits) <= 11) {
        $digits = '55' . $digits;
    }

    // Se houver DDI duplicado por erro de entrada, mantém só um.
    while (str_starts_with($digits, '5555') && strlen($digits) > 13) {
        $digits = substr($digits, 2);
    }

    return $digits;
}

function load_whatsapp_config(): array {
    $cfg = [];
    foreach (db()->query("SELECT chave, valor FROM whatsapp_config")->fetchAll() as $r) {
        $cfg[$r['chave']] = $r['valor'];
    }
    return $cfg;
}

function mp_fetch_payment(string $paymentId, string $mpToken): array {
    if ($paymentId === '' || $mpToken === '') return [];

    $ch = curl_init("https://api.mercadopago.com/v1/payments/{$paymentId}");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$mpToken}"],
        CURLOPT_TIMEOUT        => 10,
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);

    $data = $resp ? json_decode($resp, true) : [];
    return is_array($data) ? $data : [];
}

function parse_bot_external_reference(string $ref): ?array {
    $ref = trim($ref);
    if ($ref === '') return null;

    $parts = explode('|', $ref);
    if (($parts[0] ?? '') === 'BOTPIX') {
        return [
            'phone'     => normalize_phone((string)($parts[1] ?? '')),
            'ctwa_clid' => (string)($parts[2] ?? ''),
            'amount'    => (float)str_replace(',', '.', (string)($parts[3] ?? '0')),
        ];
    }

    // Compatibilidade com a referência antiga do bot: telefone|ctwa
    if (count($parts) >= 2) {
        $legacyPhone = normalize_phone((string)($parts[0] ?? ''));
        if ($legacyPhone !== '') {
            return [
                'phone'     => $legacyPhone,
                'ctwa_clid' => (string)($parts[1] ?? ''),
                'amount'    => (float)str_replace(',', '.', (string)($parts[2] ?? '0')),
            ];
        }
    }

    return null;
}

function find_client_by_phone(string $phone): ?array {
    if ($phone === '') return null;

    $rows = db()->query(
        "SELECT id, nome, telefone, data_vencimento
         FROM clientes
         WHERE telefone IS NOT NULL AND telefone <> ''
         ORDER BY id ASC"
    )->fetchAll();

    foreach ($rows as $row) {
        if (normalize_phone((string)($row['telefone'] ?? '')) === $phone) {
            return $row;
        }
    }
    return null;
}

function next_due_date(?string $currentVenc): string {
    $base = $currentVenc ?: date('Y-m-d');
    $parts = explode('-', $base);
    if (count($parts) !== 3) {
        return date('Y-m-d', strtotime('+30 days'));
    }

    $ano = (int)$parts[0];
    $mes = (int)$parts[1];
    $dia = (int)$parts[2];

    $novoMes = $mes + 1;
    $novoAno = $ano;
    if ($novoMes > 12) { $novoMes = 1; $novoAno++; }

    $diasNoMes = cal_days_in_month(CAL_GREGORIAN, $novoMes, $novoAno);
    $novoDia = min($dia, $diasNoMes);

    return sprintf('%04d-%02d-%02d', $novoAno, $novoMes, $novoDia);
}

function find_product_by_amount(float $amount): ?array {
    if ($amount <= 0) return null;

    $stmt = db()->prepare(
        "SELECT id, nome, valor_padrao
         FROM produtos
         WHERE valor_padrao IS NOT NULL
           AND ABS(valor_padrao - ?) < 0.01
         ORDER BY id ASC
         LIMIT 1"
    );
    $stmt->execute([$amount]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function ensure_client_product(int $clientId, ?array $product, float $amount): void {
    if ($clientId <= 0 || empty($product['id'])) return;

    $chk = db()->prepare("SELECT id FROM cliente_produtos WHERE cliente_id = ? AND produto_id = ? LIMIT 1");
    $chk->execute([$clientId, (int)$product['id']]);
    if ($chk->fetchColumn()) return;

    db()->prepare("INSERT INTO cliente_produtos (cliente_id, produto_id, subcategoria_id, valor) VALUES (?,?,NULL,?)")
        ->execute([$clientId, (int)$product['id'], $amount > 0 ? $amount : null]);
}

function ensure_bot_client(array $mpData, array $botRef): array {
    $phone = normalize_phone((string)($botRef['phone'] ?? ''));
    if ($phone === '') fail('Pagamento do bot sem telefone válido');

    $client = find_client_by_phone($phone);
    $amount = (float)($mpData['transaction_amount'] ?? $botRef['amount'] ?? 0);
    $product = find_product_by_amount($amount);

    if ($client) {
        ensure_client_product((int)$client['id'], $product, $amount);
        return $client;
    }

    $payer = is_array($mpData['payer'] ?? null) ? $mpData['payer'] : [];
    $payerName = trim(((string)($payer['first_name'] ?? '')) . ' ' . ((string)($payer['last_name'] ?? '')));
    $normalizedName = strtolower(trim($payerName));
    if ($normalizedName === '' || $normalizedName === 'cliente whatsapp' || $normalizedName === 'cliente') {
        $payerName = 'Cliente WhatsApp ' . substr($phone, -4);
    }

    $detalhes = 'Criado automaticamente via bot /pix';
    db()->prepare(
        "INSERT INTO clientes (nome, usuario, senha, telefone, notas, detalhes, data_vencimento)
         VALUES (?,?,?,?,?,?,?)"
    )->execute([
        $payerName,
        null,
        null,
        $phone,
        null,
        $detalhes,
        next_due_date(null),
    ]);
    $clientId = (int)db()->lastInsertId();

    ensure_client_product($clientId, $product, $amount);

    return [
        'id'              => $clientId,
        'nome'            => $payerName,
        'telefone'        => $phone,
        'data_vencimento' => next_due_date(null),
    ];
}

function send_wuzapi_text(array $cfg, string $phone, string $message): void {
    $phone = normalize_phone($phone);
    if ($phone === '' || trim($message) === '') return;

    $wuzapiToken = (string)($cfg['wuzapi_token'] ?? '');
    $wuzapiBase  = rtrim((string)($cfg['wuzapi_url'] ?? ''), '/');
    $wuzapiBase  = preg_replace('#/chat/send/(text|image).*$#', '', $wuzapiBase);
    if ($wuzapiToken === '' || $wuzapiBase === '') return;

    $ch = curl_init($wuzapiBase . '/chat/send/text');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['Phone' => $phone, 'Body' => $message]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Token: ' . $wuzapiToken, 'Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 15,
    ]);
    curl_exec($ch);
    curl_close($ch);
}

/**
 * Cria um cliente/revendedor no painel Servex via API
 */
function create_servex_client(array $cfg, array $data): array {
    $apiKey = trim((string)($cfg['servex_api_key'] ?? ''));
    if ($apiKey === '') return ['success' => false, 'error' => 'API Key Servex não configurada'];

    // Endpoint para criar revendedor (já que são 10 logins/créditos)
    $url = "https://servex.ws/api/resellers";
    
    $payload = [
        'name'           => $data['name'],
        'username'       => $data['username'],
        'password'       => $data['password'],
        'max_users'      => $data['max_users'],
        'account_type'   => 'validity', // Por validade conforme solicitado
        'expiration_date' => date('Y-m-d', strtotime('+' . $data['duration'] . ' days')),
        'category_ids'   => $data['category_ids'] ?? [1], // Usa a categoria informada ou a padrão
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json'
        ],
        CURLOPT_TIMEOUT        => 20,
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 200 && $httpCode < 300) {
        return ['success' => true];
    }

    return ['success' => false, 'error' => "Erro API Servex ($httpCode): $response"];
}

/**
 * Envia um evento de conversão (Purchase) para a Meta Conversions API.
 */
function send_meta_conversion(array $cfg, string $phone, float $amount, ?string $ctwaClid): void {
    $pixelId = trim((string)($cfg['meta_pixel_id'] ?? ''));
    $accessToken = trim((string)($cfg['meta_access_token'] ?? ''));
    
    if ($pixelId === '' || $accessToken === '' || !$ctwaClid) return;

    $url = "https://graph.facebook.com/v19.0/{$pixelId}/events";
    
    $eventData = [
        'data' => [
            [
                'event_name' => 'Purchase',
                'event_time' => time(),
                'action_source' => 'chat',
                'user_data' => [
                    'ph' => [hash('sha256', $phone)],
                    'external_id' => [hash('sha256', $phone)],
                    'ctwa_clid' => $ctwaClid
                ],
                'custom_data' => [
                    'value' => $amount,
                    'currency' => 'BRL'
                ]
            ]
        ],
        'access_token' => $accessToken
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($eventData),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 10
    ]);
    curl_exec($ch);
    curl_close($ch);
}

function register_bot_payment(array $mpData, string $paymentId): ?array {
    $botRef = parse_bot_external_reference((string)($mpData['external_reference'] ?? ''));
    if (!$botRef) return null;

    // Se o cliente já existia, buscamos ele para saber o vencimento atual
    $phone = normalize_phone((string)($botRef['phone'] ?? ''));
    $existingClient = find_client_by_phone($phone);

    $client = ensure_bot_client($mpData, $botRef);
    $clientId = (int)$client['id'];
    
    // Se o cliente já existia, incrementamos o vencimento. 
    // Se era novo, o ensure_bot_client já definiu o vencimento para +30 dias.
    $newDue = $client['data_vencimento'];
    if ($existingClient) {
        $newDue = next_due_date($existingClient['data_vencimento'] ?? null);
        db()->prepare("UPDATE clientes SET data_vencimento = ? WHERE id = ?")->execute([$newDue, $clientId]);
    }

    $trx = is_array($mpData['point_of_interaction']['transaction_data'] ?? null)
        ? $mpData['point_of_interaction']['transaction_data']
        : [];
    $amount = (float)($mpData['transaction_amount'] ?? $botRef['amount'] ?? 0);
    $description = trim((string)($mpData['description'] ?? 'Pagamento via bot /pix'));
    $mpJson = json_encode($mpData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    db()->prepare(
        "INSERT INTO pagamentos_mp
            (cliente_id, template_id, payment_id, status, valor, descricao, qr_code_base64, qr_code, ticket_url, pago_em, mp_response, ctwa_clid, bot_plan_value)
         VALUES
            (?, NULL, ?, 'approved', ?, ?, ?, ?, ?, NOW(), ?, ?, ?)"
    )->execute([
        $clientId,
        $paymentId,
        $amount,
        $description,
        $trx['qr_code_base64'] ?? null,
        $trx['qr_code'] ?? null,
        $trx['ticket_url'] ?? null,
        $mpJson ?: null,
        (string)($botRef['ctwa_clid'] ?? ''),
        (float)($botRef['amount'] ?? 0) // Corrigido de 'valor' para 'amount'
    ]);

    return [
        'cliente_id'       => $clientId,
        'cliente_nome'     => $client['nome'],
        'cliente_telefone' => $client['telefone'],
        'data_vencimento'  => $newDue,
        'valor'            => $amount,
        'descricao'        => $description,
        'external_reference' => (string)($mpData['external_reference'] ?? ''),
        'ctwa_clid'        => (string)($botRef['ctwa_clid'] ?? ''),
        'bot_plan_value'   => (float)($botRef['amount'] ?? 0)
    ];
}

/**
 * Renderiza um template de mensagem substituindo {variaveis} pelos dados do cliente.
 * Usa a mesma lógica do cobranca.py para garantir consistência.
 */
function whatsapp_render_message(string $tpl, ?array $cliente, array $cfg): string {
    $prods = $cliente['produtos'] ?? [];
    $seen = []; $prodNames = []; $subNames = []; $total = 0.0;
    foreach ($prods as $p) {
        $nm = $p['produto_nome'] ?? '';
        if ($nm !== '' && !isset($seen[$nm])) { $seen[$nm] = true; $prodNames[] = $nm; }
        if (!empty($p['sub_nome'])) $subNames[] = $p['sub_nome'];
        if (isset($p['valor']) && $p['valor'] !== null) $total += (float)$p['valor'];
    }

    $fmtMoney = function($v) {
        if ($v <= 0) return '—';
        return 'R$ ' . number_format((float)$v, 2, ',', '.');
    };
    $fmtDate = function($d) {
        if (!$d) return '—';
        $ts = strtotime((string)$d);
        return $ts ? date('d/m/Y', $ts) : (string)$d;
    };

    $diasAvencer = '';
    if (!empty($cliente['data_vencimento'])) {
        $diff = (strtotime($cliente['data_vencimento']) - strtotime('today')) / 86400;
        $diasAvencer = (string)(int)round($diff);
    }

    $vars = [
        'nome'         => $cliente['nome']     ?? '',
        'usuario'      => $cliente['usuario']  ?? '',
        'senha'        => $cliente['senha']    ?? '',
        'telefone'     => $cliente['telefone'] ?? '',
        'produto'      => $prodNames ? implode(' + ', $prodNames) : '—',
        'subcategoria' => $subNames ? implode(', ', $subNames) : '—',
        'valor'        => $fmtMoney($total),
        'vencimento'   => $fmtDate($cliente['data_vencimento'] ?? null),
        'dias_avencer' => $diasAvencer,
        'detalhes'     => $cliente['detalhes'] ?? '',
        'notas'        => $cliente['notas']    ?? '',
        'pix_chave'    => $cfg['pix_chave']    ?? '',
        'pix_nome'     => $cfg['pix_nome']     ?? '',
        'pix_banco'    => $cfg['pix_banco']    ?? '',
    ];
    return preg_replace_callback('/\{([a-zA-Z_]+)\}/', function($m) use ($vars) {
        $k = strtolower($m[1]);
        return array_key_exists($k, $vars) ? (string)$vars[$k] : $m[0];
    }, $tpl);
}

// ---- Roteamento ----
$action = $_GET['action'] ?? '';

try {
    switch ($action) {

        // ---------- AUTH ----------
        case 'login': {
            $b = json_body();
            $user = trim($b['usuario'] ?? '');
            $pass = (string)($b['senha'] ?? '');
            if ($user === '' || $pass === '') fail('Usuário e senha são obrigatórios');

            $stmt = db()->prepare("SELECT id, usuario, senha_hash, nome FROM admins WHERE usuario = ? LIMIT 1");
            $stmt->execute([$user]);
            $admin = $stmt->fetch();

            $hash = hash('sha256', $pass);
            if (!$admin || !hash_equals($admin['senha_hash'], $hash)) {
                fail('Usuário ou senha inválidos', 401);
            }

            session_regenerate_id(true);
            $_SESSION['admin_id']   = (int)$admin['id'];
            $_SESSION['admin_user'] = $admin['usuario'];
            log_action((int)$admin['id'], 'login');

            ok(['user' => ['id' => (int)$admin['id'], 'usuario' => $admin['usuario'], 'nome' => $admin['nome']]]);
            break;
        }

        case 'logout': {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            session_destroy();
            ok();
            break;
        }

        case 'me': {
            if (empty($_SESSION['admin_id'])) ok(['user' => null]);
            ok(['user' => ['id' => $_SESSION['admin_id'], 'usuario' => $_SESSION['admin_user']]]);
            break;
        }

        // ---------- PRODUTOS ----------
        case 'produtos.list': {
            $me = require_auth();
            $rows = db()->query("SELECT id, nome, valor_padrao, criado_em FROM produtos ORDER BY nome ASC")->fetchAll();
            // Pré-carregar subcategorias
            $subRows = db()->query("SELECT id, produto_id, nome FROM subcategorias ORDER BY id ASC")->fetchAll();
            $subMap = [];
            foreach ($subRows as $s) {
                $pid = (int)$s['produto_id'];
                if (!isset($subMap[$pid])) $subMap[$pid] = [];
                $subMap[$pid][] = ['id' => (int)$s['id'], 'nome' => $s['nome']];
            }
            foreach ($rows as &$r) {
                $r['valor_padrao'] = $r['valor_padrao'] !== null ? (float)$r['valor_padrao'] : null;
                $cnt = db()->prepare("SELECT COUNT(DISTINCT cliente_id) as c FROM cliente_produtos WHERE produto_id = ?");
                $cnt->execute([$r['id']]);
                $r['clientes_count'] = (int)$cnt->fetch()['c'];
                $r['subcategorias'] = $subMap[(int)$r['id']] ?? [];
            }
            ok(['produtos' => $rows]);
            break;
        }

        case 'produtos.save': {
            $me = require_auth();
            $b = json_body();
            $nome = trim((string)($b['nome'] ?? ''));
            if ($nome === '') fail('Nome do produto é obrigatório');
            $valor = (isset($b['valor_padrao']) && $b['valor_padrao'] !== '' && $b['valor_padrao'] !== null) ? (float)$b['valor_padrao'] : null;
            $id = isset($b['id']) ? (int)$b['id'] : 0;
            $merge = !empty($b['merge']);

            // Verificar se já existe outro produto com esse nome
            $chk = db()->prepare("SELECT id FROM produtos WHERE nome = ? AND id != ? LIMIT 1");
            $chk->execute([$nome, $id]);
            $existing = $chk->fetch();

            if ($existing && !$merge) {
                ok(['confirm_merge' => true, 'existing_id' => (int)$existing['id'], 'message' => "O produto \"{$nome}\" já existe. Deseja unificar os clientes neste produto?"]);
                break;
            }

            if ($existing && $merge && $id > 0) {
                // Mesclar: mover todos os cliente_produtos do produto $id para o existente
                $targetId = (int)$existing['id'];
                // Para cada vínculo do produto antigo, se o cliente já tem o produto destino, remove o duplicado; senão, redireciona
                $links = db()->prepare("SELECT id, cliente_id FROM cliente_produtos WHERE produto_id = ?");
                $links->execute([$id]);
                foreach ($links->fetchAll() as $link) {
                    $dupChk = db()->prepare("SELECT id FROM cliente_produtos WHERE cliente_id = ? AND produto_id = ? LIMIT 1");
                    $dupChk->execute([$link['cliente_id'], $targetId]);
                    if ($dupChk->fetch()) {
                        // Cliente já tem o produto destino, remover o vínculo antigo
                        db()->prepare("DELETE FROM cliente_produtos WHERE id = ?")->execute([$link['id']]);
                    } else {
                        // Mover para o produto destino
                        db()->prepare("UPDATE cliente_produtos SET produto_id = ? WHERE id = ?")->execute([$targetId, $link['id']]);
                    }
                }
                // Remover o produto antigo
                db()->prepare("DELETE FROM produtos WHERE id = ?")->execute([$id]);
                log_action($me['id'], 'produto.merge', "id={$id} -> target={$targetId} nome={$nome}");
                ok(['id' => $targetId, 'merged' => true]);
                break;
            }

            if ($id > 0) {
                $stmt = db()->prepare("UPDATE produtos SET nome=?, valor_padrao=? WHERE id=?");
                $stmt->execute([$nome, $valor, $id]);
                log_action($me['id'], 'produto.update', "id={$id} nome={$nome}");
                ok(['id' => $id]);
            } else {
                // Para criação, verificar duplicata também
                if ($existing) {
                    ok(['id' => (int)$existing['id'], 'already_exists' => true]);
                    break;
                }
                $stmt = db()->prepare("INSERT INTO produtos (nome, valor_padrao) VALUES (?, ?)");
                $stmt->execute([$nome, $valor]);
                $newId = (int)db()->lastInsertId();
                log_action($me['id'], 'produto.create', "id={$newId} nome={$nome}");
                ok(['id' => $newId]);
            }
            break;
        }

        case 'produtos.delete': {
            $me = require_auth();
            $b = json_body();
            $id = (int)($b['id'] ?? 0);
            if ($id <= 0) fail('ID inválido');

            // Verificar se algum cliente usa este produto
            $cnt = db()->prepare("SELECT COUNT(DISTINCT cliente_id) as c FROM cliente_produtos WHERE produto_id = ?");
            $cnt->execute([$id]);
            $count = (int)$cnt->fetch()['c'];

            $force = !empty($b['force']);
            if ($count > 0 && !$force) {
                ok(['confirm' => true, 'clientes_count' => $count, 'message' => "Este produto está atribuído a {$count} cliente(s). Deseja mesmo remover?"]);
                break;
            }

            // Remover vínculos e depois o produto
            $stmt = db()->prepare("DELETE FROM cliente_produtos WHERE produto_id = ?");
            $stmt->execute([$id]);
            $stmt = db()->prepare("DELETE FROM produtos WHERE id = ?");
            $stmt->execute([$id]);
            log_action($me['id'], 'produto.delete', "id={$id} clientes_afetados={$count}");
            ok();
            break;
        }

        // ---------- CLIENTES ----------
        case 'clients.list': {
            $me = require_auth();
            $q  = trim($_GET['q'] ?? '');
            $status = $_GET['status'] ?? 'all';

            $sql = "SELECT DISTINCT c.id, c.nome, c.usuario, c.senha, c.telefone, c.notas, c.detalhes, c.data_vencimento, c.criado_em, c.atualizado_em FROM clientes c";
            $params = [];

            if ($q !== '') {
                $sql .= " LEFT JOIN cliente_produtos cp2 ON cp2.cliente_id = c.id LEFT JOIN produtos p2 ON p2.id = cp2.produto_id";
                $sql .= " WHERE (c.nome LIKE ? OR c.usuario LIKE ? OR c.telefone LIKE ? OR c.detalhes LIKE ? OR c.notas LIKE ? OR p2.nome LIKE ?)";
                $like = "%{$q}%";
                $params = [$like, $like, $like, $like, $like, $like];
            }

            $sql .= " ORDER BY (c.data_vencimento IS NULL), c.data_vencimento ASC, c.nome ASC";

            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();

            // Pré-carregar todos os produtos de clientes (com subcategoria)
            $cpStmt = db()->query("SELECT cp.cliente_id, cp.produto_id, cp.subcategoria_id, cp.valor, p.nome as produto_nome, p.valor_padrao, s.nome as sub_nome FROM cliente_produtos cp LEFT JOIN produtos p ON p.id = cp.produto_id LEFT JOIN subcategorias s ON s.id = cp.subcategoria_id ORDER BY cp.id ASC");
            $cpAll = $cpStmt->fetchAll();
            $cpMap = [];
            foreach ($cpAll as $cp) {
                $cid = (int)$cp['cliente_id'];
                if (!isset($cpMap[$cid])) $cpMap[$cid] = [];
                $cpMap[$cid][] = [
                    'produto_id' => (int)$cp['produto_id'],
                    'nome' => $cp['produto_nome'],
                    'subcategoria_id' => $cp['subcategoria_id'] ? (int)$cp['subcategoria_id'] : null,
                    'subcategoria' => $cp['sub_nome'] ?? null,
                    'valor' => $cp['valor'] !== null ? (float)$cp['valor'] : null,
                    'valor_padrao' => $cp['valor_padrao'] !== null ? (float)$cp['valor_padrao'] : null,
                ];
            }

            $today = new DateTimeImmutable('today');
            $filtered = [];
            foreach ($rows as $r) {
                $cid = (int)$r['id'];
                $r['produtos'] = $cpMap[$cid] ?? [];
                $s = 'no_date';
                if (!empty($r['data_vencimento'])) {
                    $due = new DateTimeImmutable($r['data_vencimento']);
                    $days = (int)$today->diff($due)->format('%r%a');
                    if ($days < 0) $s = 'expired';
                    elseif ($days <= 7) $s = 'near';
                    else $s = 'active';
                }
                $r['status'] = $s;
                if ($status !== 'all') {
                    if ($status === 'active' && $s !== 'active' && $s !== 'near') continue;
                    elseif ($status !== 'active' && $s !== $status) continue;
                }
                $filtered[] = $r;
            }

            ok(['clients' => $filtered]);
            break;
        }

        case 'clients.save': {
            $me = require_auth();
            $b  = json_body();
            $nome = trim((string)($b['nome'] ?? ''));
            if ($nome === '') fail('Nome é obrigatório');

            $payload = [
                'nome'            => $nome,
                'usuario'         => !empty($b['usuario'])  ? trim((string)$b['usuario'])  : null,
                'senha'           => !empty($b['senha'])    ? (string)$b['senha']          : null,
                'telefone'        => !empty($b['telefone']) ? normalize_phone((string)$b['telefone']) : null,
                'notas'           => isset($b['notas']) ? trim((string)$b['notas']) : null,
                'detalhes'        => !empty($b['detalhes']) ? trim((string)$b['detalhes']) : null,
                'data_vencimento' => !empty($b['data_vencimento']) ? (string)$b['data_vencimento'] : null,
            ];
            if ($payload['notas'] === '') $payload['notas'] = null;

            $produtos = isset($b['produtos']) && is_array($b['produtos']) ? $b['produtos'] : [];

            $id = isset($b['id']) ? (int)$b['id'] : 0;

            if ($id > 0) {
                $stmt = db()->prepare("UPDATE clientes SET nome=?, usuario=?, senha=?, telefone=?, notas=?, detalhes=?, data_vencimento=? WHERE id=?");
                $stmt->execute([
                    $payload['nome'], $payload['usuario'], $payload['senha'], $payload['telefone'],
                    $payload['notas'], $payload['detalhes'], $payload['data_vencimento'], $id
                ]);
                // Atualizar produtos: remove todos e re-insere
                db()->prepare("DELETE FROM cliente_produtos WHERE cliente_id = ?")->execute([$id]);
                foreach ($produtos as $p) {
                    $pid = (int)($p['produto_id'] ?? 0);
                    if ($pid <= 0) continue;
                    $v = (isset($p['valor']) && $p['valor'] !== '' && $p['valor'] !== null) ? (float)$p['valor'] : null;
                    $sid = (isset($p['subcategoria_id']) && $p['subcategoria_id']) ? (int)$p['subcategoria_id'] : null;
                    db()->prepare("INSERT INTO cliente_produtos (cliente_id, produto_id, subcategoria_id, valor) VALUES (?,?,?,?)")->execute([$id, $pid, $sid, $v]);
                }
                log_action($me['id'], 'client.update', "id={$id} nome={$nome}");
                ok(['id' => $id]);
            } else {
                $stmt = db()->prepare("INSERT INTO clientes (nome, usuario, senha, telefone, notas, detalhes, data_vencimento) VALUES (?,?,?,?,?,?,?)");
                $stmt->execute([
                    $payload['nome'], $payload['usuario'], $payload['senha'], $payload['telefone'],
                    $payload['notas'], $payload['detalhes'], $payload['data_vencimento']
                ]);
                $newId = (int)db()->lastInsertId();
                foreach ($produtos as $p) {
                    $pid = (int)($p['produto_id'] ?? 0);
                    if ($pid <= 0) continue;
                    $v = (isset($p['valor']) && $p['valor'] !== '' && $p['valor'] !== null) ? (float)$p['valor'] : null;
                    $sid = (isset($p['subcategoria_id']) && $p['subcategoria_id']) ? (int)$p['subcategoria_id'] : null;
                    db()->prepare("INSERT INTO cliente_produtos (cliente_id, produto_id, subcategoria_id, valor) VALUES (?,?,?,?)")->execute([$newId, $pid, $sid, $v]);
                }
                log_action($me['id'], 'client.create', "id={$newId} nome={$nome}");
                ok(['id' => $newId]);
            }
            break;
        }

        case 'clients.notas': {
            $me = require_auth();
            $b = json_body();
            $id = (int)($b['id'] ?? 0);
            if ($id <= 0) fail('ID inválido');
            $notas = isset($b['notas']) ? trim((string)$b['notas']) : null;
            if ($notas === '') $notas = null;
            db()->prepare("UPDATE clientes SET notas = ? WHERE id = ?")->execute([$notas, $id]);
            log_action($me['id'], 'client.notas', "id={$id}");
            ok(['id' => $id, 'notas' => $notas]);
            break;
        }

        case 'clients.delete': {
            $me = require_auth();
            $b  = json_body();
            $id = (int)($b['id'] ?? 0);
            if ($id <= 0) fail('ID inválido');

            $stmt = db()->prepare("DELETE FROM clientes WHERE id = ?");
            $stmt->execute([$id]);
            log_action($me['id'], 'client.delete', "id={$id}");
            ok();
            break;
        }

        // ---------- LEADS ----------
        case 'leads.list': {
            $me = require_auth();
            $status = $_GET['status'] ?? 'all';
            $q = trim($_GET['q'] ?? '');

            // Garantir que a tabela existe (Lazy Create)
            try {
                db()->query("SELECT 1 FROM leads LIMIT 1");
            } catch (Exception $e) {
                db()->exec("CREATE TABLE IF NOT EXISTS `leads` (
                  `id` int(11) NOT NULL AUTO_INCREMENT,
                  `telefone` varchar(30) NOT NULL,
                  `nome` varchar(150) DEFAULT NULL,
                  `status` varchar(50) DEFAULT 'novo',
                  `ctwa_clid` varchar(255) DEFAULT NULL,
                  `ultima_mensagem` text DEFAULT NULL,
                  `ultima_interacao` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                  `follow_up_15m` tinyint(1) DEFAULT 0,
                  `follow_up_24h` tinyint(1) DEFAULT 0,
                  `follow_up_3d` tinyint(1) DEFAULT 0,
                  `criado_em` timestamp NULL DEFAULT current_timestamp(),
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `telefone` (`telefone`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }

            // Garantir que pagamentos_mp tem ctwa_clid
            try {
                db()->query("SELECT ctwa_clid FROM pagamentos_mp LIMIT 1");
            } catch (Exception $e) {
                db()->exec("ALTER TABLE pagamentos_mp ADD COLUMN ctwa_clid varchar(255) DEFAULT NULL");
            }

            // Garantir que pagamentos_mp tem bot_plan_value
            try {
                db()->query("SELECT bot_plan_value FROM pagamentos_mp LIMIT 1");
            } catch (Exception $e) {
                db()->exec("ALTER TABLE pagamentos_mp ADD COLUMN bot_plan_value decimal(10,2) DEFAULT NULL");
            }

            $sql = "SELECT * FROM leads";
            $params = [];
            $where = [];

            if ($status !== 'all') {
                $where[] = "status = ?";
                $params[] = $status;
            }
            if ($q !== '') {
                $where[] = "(nome LIKE ? OR telefone LIKE ? OR ultima_mensagem LIKE ?)";
                $like = "%{$q}%";
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            }

            if (!empty($where)) {
                $sql .= " WHERE " . implode(" AND ", $where);
            }

            $sql .= " ORDER BY ultima_interacao DESC";
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            ok(['leads' => $stmt->fetchAll()]);
            break;
        }

        case 'leads.save': {
            $me = require_auth();
            $b = json_body();
            $id = (int)($b['id'] ?? 0);
            if ($id <= 0) fail('ID inválido');

            $nome = trim((string)($b['nome'] ?? ''));
            $status = trim((string)($b['status'] ?? ''));

            $stmt = db()->prepare("UPDATE leads SET nome = ?, status = ? WHERE id = ?");
            $stmt->execute([$nome, $status, $id]);
            log_action($me['id'], 'lead.update', "id={$id} status={$status}");
            ok(['id' => $id]);
            break;
        }

        case 'leads.delete': {
            $me = require_auth();
            $b = json_body();
            $id = (int)($b['id'] ?? 0);
            if ($id <= 0) fail('ID inválido');

            db()->prepare("DELETE FROM leads WHERE id = ?")->execute([$id]);
            log_action($me['id'], 'lead.delete', "id={$id}");
            ok();
            break;
        }

        // ---------- SUBCATEGORIAS ----------
        case 'subcategorias.save': {
            $me = require_auth();
            $b = json_body();
            $nome = trim((string)($b['nome'] ?? ''));
            if ($nome === '') fail('Nome da subcategoria é obrigatório');
            $produtoId = (int)($b['produto_id'] ?? 0);
            if ($produtoId <= 0) fail('Produto inválido');
            $id = isset($b['id']) ? (int)$b['id'] : 0;

            if ($id > 0) {
                $stmt = db()->prepare("UPDATE subcategorias SET nome=? WHERE id=?");
                $stmt->execute([$nome, $id]);
                log_action($me['id'], 'subcategoria.update', "id={$id} nome={$nome}");
                ok(['id' => $id]);
            } else {
                $stmt = db()->prepare("INSERT INTO subcategorias (produto_id, nome) VALUES (?, ?)");
                $stmt->execute([$produtoId, $nome]);
                $newId = (int)db()->lastInsertId();
                log_action($me['id'], 'subcategoria.create', "id={$newId} produto={$produtoId} nome={$nome}");
                ok(['id' => $newId]);
            }
            break;
        }

        case 'subcategorias.delete': {
            $me = require_auth();
            $b = json_body();
            $id = (int)($b['id'] ?? 0);
            if ($id <= 0) fail('ID inválido');
            // Limpar referências em cliente_produtos
            db()->prepare("UPDATE cliente_produtos SET subcategoria_id = NULL WHERE subcategoria_id = ?")->execute([$id]);
            db()->prepare("DELETE FROM subcategorias WHERE id = ?")->execute([$id]);
            log_action($me['id'], 'subcategoria.delete', "id={$id}");
            ok();
            break;
        }

        // ---------- SENHA ADMIN ----------
        case 'password.change': {
            $me = require_auth();
            $b  = json_body();
            $cur = (string)($b['current'] ?? '');
            $new = (string)($b['new'] ?? '');
            if (strlen($new) < 4) fail('A nova senha deve ter ao menos 4 caracteres');

            $stmt = db()->prepare("SELECT senha_hash FROM admins WHERE id = ?");
            $stmt->execute([$me['id']]);
            $row = $stmt->fetch();
            if (!$row || !hash_equals($row['senha_hash'], hash('sha256', $cur))) {
                fail('Senha atual incorreta', 401);
            }

            $stmt = db()->prepare("UPDATE admins SET senha_hash = ? WHERE id = ?");
            $stmt->execute([hash('sha256', $new), $me['id']]);
            log_action($me['id'], 'password.change');
            ok();
            break;
        }

        // ---------- WHATSAPP: TEMPLATES ----------
        case 'whatsapp.templates.list': {
            require_auth();
            $rows = db()->query(
                "SELECT id, nome, ativo, tipo, gatilho, filtros, mensagem, criado_em, atualizado_em
                 FROM whatsapp_templates ORDER BY id ASC"
            )->fetchAll();
            foreach ($rows as &$r) {
                $r['ativo']   = (int)$r['ativo'];
                $r['gatilho'] = json_decode($r['gatilho'] ?: '{}', true) ?: new stdClass();
                $r['filtros'] = json_decode($r['filtros'] ?: '{}', true) ?: new stdClass();
            }
            ok(['templates' => $rows]);
            break;
        }

        case 'whatsapp.templates.save': {
            $me = require_auth();
            $b  = json_body();
            $id       = (int)($b['id'] ?? 0);
            $nome     = trim((string)($b['nome'] ?? ''));
            $tipo     = trim((string)($b['tipo'] ?? ''));
            $ativo    = !empty($b['ativo']) ? 1 : 0;
            $gatilho  = is_array($b['gatilho'] ?? null) ? $b['gatilho'] : [];
            $filtros  = is_array($b['filtros'] ?? null) ? $b['filtros'] : [];
            $mensagem = (string)($b['mensagem'] ?? '');

            if ($nome === '')                                                   fail('Nome obrigatório');
            if (!in_array($tipo, ['days_before','due_date','holiday','promo','manual'], true)) fail('Tipo inválido');
            if (trim($mensagem) === '')                                         fail('Mensagem obrigatória');
            if ($tipo === 'days_before' && !isset($gatilho['dias']))            fail('Configure o número de dias');
            if ($tipo === 'holiday' && empty($gatilho['feriado_slug']) && empty($gatilho['data_fixa'])) fail('Selecione o feriado');
            if ($tipo === 'promo' && empty($gatilho['data']))                   fail('Defina a data da promoção');

            $gJson = json_encode($gatilho, JSON_UNESCAPED_UNICODE);
            $fJson = json_encode($filtros, JSON_UNESCAPED_UNICODE);

            if ($id > 0) {
                $stmt = db()->prepare(
                    "UPDATE whatsapp_templates
                       SET nome=?, ativo=?, tipo=?, gatilho=?, filtros=?, mensagem=?
                     WHERE id=?"
                );
                $stmt->execute([$nome, $ativo, $tipo, $gJson, $fJson, $mensagem, $id]);
                log_action($me['id'], 'whatsapp.template.update', "id={$id} nome={$nome}");
            } else {
                $stmt = db()->prepare(
                    "INSERT INTO whatsapp_templates (nome, ativo, tipo, gatilho, filtros, mensagem)
                     VALUES (?,?,?,?,?,?)"
                );
                $stmt->execute([$nome, $ativo, $tipo, $gJson, $fJson, $mensagem]);
                $id = (int)db()->lastInsertId();
                log_action($me['id'], 'whatsapp.template.create', "id={$id} nome={$nome}");
            }
            ok(['id' => $id]);
            break;
        }

        case 'whatsapp.templates.toggle': {
            $me = require_auth();
            $b = json_body();
            $id = (int)($b['id'] ?? 0);
            $ativo = !empty($b['ativo']) ? 1 : 0;
            if ($id <= 0) fail('ID inválido');
            db()->prepare("UPDATE whatsapp_templates SET ativo=? WHERE id=?")->execute([$ativo, $id]);
            log_action($me['id'], 'whatsapp.template.toggle', "id={$id} ativo={$ativo}");
            ok();
            break;
        }

        case 'whatsapp.templates.delete': {
            $me = require_auth();
            $b = json_body();
            $id = (int)($b['id'] ?? 0);
            if ($id <= 0) fail('ID inválido');
            db()->prepare("DELETE FROM whatsapp_templates WHERE id=?")->execute([$id]);
            log_action($me['id'], 'whatsapp.template.delete', "id={$id}");
            ok();
            break;
        }

        // ---------- WHATSAPP: EXECUTAR TEMPLATE (botão Disparar) ----------
        case 'whatsapp.template.run': {
            $me = require_auth();
            $b = json_body();
            $tplId = (int)($b['id'] ?? 0);
            if (!$tplId) fail('ID do template não informado');

            $tpl = db()->prepare("SELECT * FROM whatsapp_templates WHERE id=? AND ativo=1");
            $tpl->execute([$tplId]);
            $tpl = $tpl->fetch(PDO::FETCH_ASSOC);
            if (!$tpl) fail('Template não encontrado ou inativo');

            $filtros = json_decode($tpl['filtros'] ?? '{}', true) ?: [];

            // Monta lista de clientes com filtros
            $where = ["c.telefone IS NOT NULL", "c.telefone != ''"];
            $params = [];
            $status = $filtros['status'] ?? [];
            if (in_array('active', $status))  $where[] = "c.data_vencimento >= CURDATE()";
            if (in_array('expired', $status)) $where[] = "c.data_vencimento < CURDATE()";
            $prodIds = $filtros['produto_ids'] ?? [];
            $joinProd = '';
            if (!empty($prodIds)) {
                $joinProd = "JOIN cliente_produtos cp ON cp.cliente_id = c.id";
                $placeholders = implode(',', array_fill(0, count($prodIds), '?'));
                $where[] = "cp.produto_id IN ($placeholders)";
                $params = array_merge($params, $prodIds);
            }
            $sql = "SELECT DISTINCT c.id FROM clientes c $joinProd WHERE " . implode(' AND ', $where) . " LIMIT 100";
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $clientIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if (empty($clientIds)) {
                ok(['job_id' => null, 'total' => 0, 'message' => 'Nenhum cliente atende aos filtros']);
            }

            // Cria job com token de segurança para o worker
            $workerToken = bin2hex(random_bytes(16));
            db()->prepare("INSERT INTO whatsapp_jobs (template_id, admin_id, status, total, worker_token, client_ids) VALUES (?,?,?,?,?,?)")
                ->execute([$tplId, $me['id'], 'running', count($clientIds), $workerToken, json_encode($clientIds)]);
            $jobId = (int)db()->lastInsertId();

            // Libera o lock da sessão ANTES de disparar o worker
            // (sem isso, o worker fica bloqueado em session_start() e morre quando o curl fecha)
            session_write_close();

            // Fire-and-forget: dispara worker via curl com timeout curtíssimo
            // O worker continua rodando no servidor mesmo após o timeout do curl
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $workerUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['SCRIPT_NAME'] . '?action=whatsapp.job.worker';
            $wch = curl_init($workerUrl);
            curl_setopt_array($wch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode(['job_id' => $jobId, 'token' => $workerToken]),
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT_MS     => 5000,
                CURLOPT_NOSIGNAL       => 1,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_FRESH_CONNECT  => true,
            ]);
            curl_exec($wch); // timeout esperado — worker continua no servidor
            curl_close($wch);

            log_action($me['id'], 'whatsapp.template.run', "template={$tplId} job={$jobId} clients=" . count($clientIds));
            ok(['job_id' => $jobId, 'total' => count($clientIds)]);
            break;
        }

        // ---------- WHATSAPP: WORKER (processamento em background) ----------
        case 'whatsapp.job.worker': {
            @ignore_user_abort(true);
            @set_time_limit(0);

            $b = json_body();
            $jobId = (int)($b['job_id'] ?? 0);
            $token = trim($b['token'] ?? '');
            if (!$jobId || !$token) exit;

            // Try-catch PRÓPRIO do worker — impede que exceções propaguem
            // para o catch global (que chamaria fail() e mataria o processo)
            try {

            $jobStmt = db()->prepare("SELECT * FROM whatsapp_jobs WHERE id=? AND worker_token=? AND status='running'");
            $jobStmt->execute([$jobId, $token]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) exit;

            // Responde ao curl IMEDIATAMENTE — curl fecha limpo (sem timeout)
            // PHP continua rodando via fastcgi_finish_request
            $earlyResp = '{"ok":true}';
            header('Content-Length: ' . strlen($earlyResp));
            echo $earlyResp;
            while (ob_get_level() > 0) ob_end_flush();
            flush();
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

            $tplId = (int)$job['template_id'];
            $clientIds = json_decode($job['client_ids'] ?? '[]', true) ?: [];

            $tplStmt = db()->prepare("SELECT * FROM whatsapp_templates WHERE id=?");
            $tplStmt->execute([$tplId]);
            $tpl = $tplStmt->fetch(PDO::FETCH_ASSOC);
            if (!$tpl) {
                db()->prepare("UPDATE whatsapp_jobs SET status='failed', finished_at=NOW() WHERE id=?")->execute([$jobId]);
                exit;
            }

            $cfgRows = db()->query("SELECT chave, valor FROM whatsapp_config")->fetchAll();
            $cfg = [];
            foreach ($cfgRows as $r) $cfg[$r['chave']] = $r['valor'];
            $wuzapiBase  = rtrim($cfg['wuzapi_url'] ?? '', '/');
            $wuzapiBase  = preg_replace('#/chat/send/(text|image).*$#', '', $wuzapiBase);
            $wuzapiUrl   = $wuzapiBase . '/chat/send/text';
            $wuzapiToken = $cfg['wuzapi_token'] ?? '';
            $mpToken     = $cfg['mp_access_token'] ?? '';
            $delayMin    = max(1, (int)($cfg['delay_min'] ?? 30));
            $delayMax    = max($delayMin, (int)($cfg['delay_max'] ?? 90));

            $msgTemplate = $tpl['mensagem'] ?? '';
            $filtros     = json_decode($tpl['filtros'] ?? '{}', true) ?: [];
            $gerarMP     = !empty($filtros['gerar_pagamento_mp']);

            $sent = 0; $failed = 0;
            $isFirst = true;

            foreach ($clientIds as $cliId) {
                // Sleep ANTES de cada cliente (exceto o primeiro)
                // Assim o último cliente não dorme, e o job termina imediatamente
                if (!$isFirst) {
                    $delaySec = rand($delayMin, $delayMax);
                    sleep($delaySec);
                }
                $isFirst = false;
                $cliStmt = db()->prepare("SELECT id, nome, telefone, data_vencimento FROM clientes WHERE id=?");
                $cliStmt->execute([$cliId]);
                $cli = $cliStmt->fetch(PDO::FETCH_ASSOC);
                if (!$cli) { $failed++; db()->prepare("UPDATE whatsapp_jobs SET failed=? WHERE id=?")->execute([$failed, $jobId]); continue; }

                $phone = normalize_phone((string)($cli['telefone'] ?? ''));
                if (strlen($phone) < 12) {
                    $failed++;
                    db()->prepare("INSERT INTO whatsapp_envios (template_id, cliente_id, telefone, mensagem_final, status, erro) VALUES (?,?,?,?,'failed',?)")
                        ->execute([$tplId, $cli['id'], $phone, '', 'Telefone inválido']);
                    db()->prepare("UPDATE whatsapp_jobs SET failed=? WHERE id=?")->execute([$failed, $jobId]);
                    continue;
                }

                $msg = $msgTemplate;
                $msg = str_replace('{nome}', $cli['nome'] ?? 'Cliente', $msg);
                $venc = $cli['data_vencimento'];
                $msg = str_replace('{vencimento}', $venc ? date('d/m/Y', strtotime($venc)) : '-', $msg);

                $prods = db()->prepare("SELECT DISTINCT cp.produto_id, p.nome, IFNULL(cp.valor, 0) AS valor FROM cliente_produtos cp LEFT JOIN produtos p ON p.id = cp.produto_id WHERE cp.cliente_id=?");
                $prods->execute([$cli['id']]);
                $prodList   = $prods->fetchAll(PDO::FETCH_ASSOC);
                $prodNome   = $prodList[0]['nome'] ?? 'Plano';
                $valorTotal = array_sum(array_map('floatval', array_column($prodList, 'valor')));
                $msg = str_replace('{produto}', $prodNome, $msg);

                $mpData = null;
                if ($gerarMP && $mpToken && $valorTotal > 0) {
                    $pendente = db()->prepare("SELECT * FROM pagamentos_mp WHERE cliente_id=? AND status='pending' AND enviado_em > DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY id DESC LIMIT 1");
                    $pendente->execute([$cli['id']]);
                    $mpRow = $pendente->fetch(PDO::FETCH_ASSOC);
                    if ($mpRow) {
                        $mpData = $mpRow;
                    } else {
                        $nomesProdutos = array_filter(array_column($prodList, 'nome'));
                        $descProd = !empty($nomesProdutos) ? implode(' + ', $nomesProdutos) : 'Plano';
                        $desc = "Tucanet - " . substr($descProd, 0, 240);
                        $ref  = "TUCANET_{$cli['id']}_" . time();
                        $payload = [
                            'transaction_amount' => (float)$valorTotal,
                            'description'        => $desc,
                            'payment_method_id'  => 'pix',
                            'external_reference' => $ref,
                            'date_of_expiration' => date('Y-m-d\TH:i:s.000P', strtotime('+7 days')),
                            'notification_url'   => $cfg['mp_webhook_url'] ?? '',
                            'payer'              => ['email' => "cliente{$cli['id']}@noreply.tucanet.site", 'first_name' => substr($cli['nome'], 0, 30)]
                        ];
                        $idemKey = bin2hex(random_bytes(16));
                        $ch = curl_init('https://api.mercadopago.com/v1/payments');
                        curl_setopt_array($ch, [
                            CURLOPT_POST           => true,
                            CURLOPT_POSTFIELDS     => json_encode($payload),
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $mpToken, 'Content-Type: application/json', 'X-Idempotency-Key: ' . $idemKey],
                            CURLOPT_TIMEOUT        => 15
                        ]);
                        $resp = curl_exec($ch);
                        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        curl_close($ch);
                        if ($httpCode === 201 || $httpCode === 200) {
                            $mpResp = json_decode($resp, true);
                            $point  = $mpResp['point_of_interaction']['transaction_data'] ?? [];
                            $mpData = ['payment_id' => (string)($mpResp['id'] ?? ''), 'qr_code' => $point['qr_code'] ?? '', 'qr_code_base64' => $point['qr_code_base64'] ?? '', 'ticket_url' => $point['ticket_url'] ?? ''];
                            db()->prepare("INSERT INTO pagamentos_mp (cliente_id, template_id, payment_id, status, valor, descricao, qr_code_base64, qr_code, ticket_url, mp_response) VALUES (?,?,?,'pending',?,?,?,?,?,?)")
                                ->execute([$cli['id'], $tplId, $mpData['payment_id'], $valorTotal, $desc, $mpData['qr_code_base64'], $mpData['qr_code'], $mpData['ticket_url'], $resp]);
                        }
                    }
                }

                $msg = str_replace('{mp_valor}',     $valorTotal > 0 ? 'R$ ' . number_format($valorTotal, 2, ',', '.') : '', $msg);
                $msg = str_replace('{mp_link}',      $mpData['ticket_url']   ?? '', $msg);
                $msg = str_replace('{mp_copia_cola}', $mpData['qr_code']     ?? '', $msg);
                $msg = str_replace('{mp_id}',        $mpData['payment_id']   ?? '', $msg);

                $errMsg = null;
                if (!$wuzapiToken || !$wuzapiUrl || $wuzapiUrl === '/chat/send/text') {
                    $errMsg = 'Wuzapi não configurado';
                } else {
                    $ch = curl_init($wuzapiUrl);
                    curl_setopt_array($ch, [
                        CURLOPT_POST           => true,
                        CURLOPT_POSTFIELDS     => json_encode(['Phone' => $phone, 'Body' => $msg]),
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_HTTPHEADER     => ['Token: ' . $wuzapiToken, 'Content-Type: application/json'],
                        CURLOPT_TIMEOUT        => 20
                    ]);
                    $resp     = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $curlErr  = curl_error($ch);
                    curl_close($ch);
                    $wuzOk = $httpCode >= 200 && $httpCode < 300;
                    if (!$wuzOk) $errMsg = 'HTTP ' . $httpCode . ($curlErr ? " curl:{$curlErr}" : '') . ' ' . substr((string)$resp, 0, 150);

                    if ($wuzOk && $mpData && !empty($mpData['qr_code_base64'])) {
                        $ch2 = curl_init($wuzapiBase . '/chat/send/image');
                        curl_setopt_array($ch2, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['Phone' => $phone, 'Image' => $mpData['qr_code_base64'], 'Caption' => 'QR Code para pagamento']), CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Token: ' . $wuzapiToken, 'Content-Type: application/json'], CURLOPT_TIMEOUT => 20]);
                        curl_exec($ch2); curl_close($ch2);
                    }
                }

                $envStatus = $errMsg ? 'failed' : 'sent';
                try {
                    db()->prepare("INSERT INTO whatsapp_envios (template_id, cliente_id, telefone, mensagem_final, status, erro) VALUES (?,?,?,?,?,?)")
                        ->execute([$tplId, $cli['id'], $phone, $msg, $envStatus, $errMsg]);
                } catch (Throwable $insertEx) {
                    error_log("[Worker job={$jobId}] INSERT whatsapp_envios falhou: " . $insertEx->getMessage());
                }

                if ($errMsg) $failed++; else $sent++;
                db()->prepare("UPDATE whatsapp_jobs SET sent=?, failed=? WHERE id=?")->execute([$sent, $failed, $jobId]);
            }

            $finalStatus = ($sent === 0 && $failed > 0) ? 'failed' : 'completed';
            db()->prepare("UPDATE whatsapp_jobs SET status=?, finished_at=NOW() WHERE id=?")->execute([$finalStatus, $jobId]);

            } catch (Throwable $workerEx) {
                error_log("[Worker job={$jobId}] Erro: " . $workerEx->getMessage() . ' em ' . $workerEx->getFile() . ':' . $workerEx->getLine());
                try { db()->prepare("UPDATE whatsapp_jobs SET status='failed', finished_at=NOW() WHERE id=?")->execute([$jobId]); } catch (Throwable $e2) {}
            }
            exit;
        }

        // ---------- WHATSAPP: STATUS DO JOB (polling) ----------
        case 'whatsapp.job.status': {
            require_auth();
            $b = json_body();
            $jobId = (int)($b['job_id'] ?? 0);
            if (!$jobId) fail('job_id obrigatório');

            $jobStmt = db()->prepare("SELECT j.*, t.nome as template_nome FROM whatsapp_jobs j LEFT JOIN whatsapp_templates t ON t.id = j.template_id WHERE j.id=?");
            $jobStmt->execute([$jobId]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) fail('Job não encontrado');

            $total  = (int)$job['total'];
            $sent   = (int)$job['sent'];
            $failed = (int)$job['failed'];
            $done   = $sent + $failed;

            // Últimos envios deste template desde o início do job
            $enviosStmt = db()->prepare(
                "SELECT we.telefone, we.status, we.erro, we.enviado_em, c.nome as cliente_nome
                 FROM whatsapp_envios we
                 LEFT JOIN clientes c ON c.id = we.cliente_id
                 WHERE we.template_id=? AND we.enviado_em >= ?
                 ORDER BY we.enviado_em DESC LIMIT 10"
            );
            $enviosStmt->execute([(int)$job['template_id'], $job['started_at']]);
            $recentEnvios = $enviosStmt->fetchAll(PDO::FETCH_ASSOC);

            ok([
                'job' => [
                    'id'             => (int)$job['id'],
                    'status'         => $job['status'],
                    'template_nome'  => $job['template_nome'],
                    'total'          => $total,
                    'sent'           => $sent,
                    'failed'         => $failed,
                    'pending'        => max(0, $total - $done),
                    'pct'            => $total > 0 ? round($done / $total * 100) : 0,
                    'started_at'     => $job['started_at'],
                    'finished_at'    => $job['finished_at'],
                ],
                'recent_envios' => $recentEnvios,
            ]);
            break;
        }

        // ---------- WHATSAPP: CONFIG ----------
        case 'whatsapp.config.get': {
            require_auth();
            $rows = db()->query("SELECT chave, valor FROM whatsapp_config")->fetchAll();
            $cfg = [];
            foreach ($rows as $r) $cfg[$r['chave']] = $r['valor'];
            // Não vazar token completo; mostra só últimos 4 chars
            if (!empty($cfg['wuzapi_token'])) {
                $t = $cfg['wuzapi_token'];
                $cfg['wuzapi_token_masked'] = strlen($t) > 4 ? str_repeat('•', max(0, strlen($t)-4)) . substr($t, -4) : $t;
            }
            ok(['config' => $cfg]);
            break;
        }

        case 'whatsapp.config.save': {
            $me = require_auth();
            $b = json_body();
            $allowed = ['wuzapi_url','wuzapi_token','delay_min','delay_max','pix_chave','pix_nome','pix_banco','cron_ativo','mp_access_token','mp_webhook_url','mp_notification_phone', 'meta_pixel_id', 'meta_access_token', 'servex_api_key', 'servex_reseller_category_id'];
            $stmt = db()->prepare(
                "INSERT INTO whatsapp_config (chave, valor) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor)"
            );
            foreach ($allowed as $k) {
                if (array_key_exists($k, $b)) {
                    $value = (string)$b[$k];
                    if ($k === 'mp_notification_phone') {
                        $value = normalize_phone($value);
                    }
                    $stmt->execute([$k, $value]);
                }
            }
            log_action($me['id'], 'whatsapp.config.save');
            ok();
            break;
        }

        // ---------- WHATSAPP: HISTÓRICO ----------
        case 'whatsapp.envios.list': {
            require_auth();
            $tplId  = isset($_GET['template_id']) ? (int)$_GET['template_id'] : 0;
            $status = trim((string)($_GET['status'] ?? ''));
            $from   = trim((string)($_GET['from']   ?? ''));
            $to     = trim((string)($_GET['to']     ?? ''));
            $limit  = max(1, min((int)($_GET['limit'] ?? 200), 1000));

            $sql = "SELECT e.id, e.template_id, e.cliente_id, e.telefone, e.mensagem_final,
                           e.status, e.erro, e.enviado_em,
                           t.nome AS template_nome, c.nome AS cliente_nome
                    FROM whatsapp_envios e
                    LEFT JOIN whatsapp_templates t ON t.id = e.template_id
                    LEFT JOIN clientes c           ON c.id = e.cliente_id
                    WHERE 1=1";
            $params = [];
            if ($tplId > 0) { $sql .= " AND e.template_id = ?"; $params[] = $tplId; }
            if ($status !== '') { $sql .= " AND e.status = ?"; $params[] = $status; }
            if ($from !== '')   { $sql .= " AND e.enviado_em >= ?"; $params[] = $from . ' 00:00:00'; }
            if ($to !== '')     { $sql .= " AND e.enviado_em <= ?"; $params[] = $to   . ' 23:59:59'; }
            $sql .= " ORDER BY e.enviado_em DESC LIMIT " . (int)$limit;

            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            ok(['envios' => $stmt->fetchAll()]);
            break;
        }

        // ---------- WHATSAPP: FERIADOS ----------
        case 'whatsapp.holidays.list': {
            require_auth();
            $year = (int)($_GET['year'] ?? date('Y'));
            // Verifica se já existe cache
            $stmt = db()->prepare("SELECT COUNT(*) FROM whatsapp_holidays_cache WHERE ano = ?");
            $stmt->execute([$year]);
            if ((int)$stmt->fetchColumn() === 0) {
                // Tenta sincronizar via BrasilAPI
                $url = "https://brasilapi.com.br/api/feriados/v1/{$year}";
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 15,
                    CURLOPT_HTTPHEADER     => ['Accept: application/json'],
                ]);
                $resp = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($resp && $code >= 200 && $code < 300) {
                    $items = json_decode($resp, true) ?: [];
                    $ins = db()->prepare(
                        "INSERT IGNORE INTO whatsapp_holidays_cache (ano, data, nome, slug, tipo)
                         VALUES (?,?,?,?,?)"
                    );
                    foreach ($items as $it) {
                        $name = $it['name'] ?? '';
                        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-',
                            iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)), '-'));
                        $ins->execute([$year, $it['date'] ?? null, $name, $slug, $it['type'] ?? null]);
                    }
                }
            }
            
            // SEMPRE garante feriados nacionais + datas comerciais estratégicas (independente do cache)
            // Datas móveis (Carnaval, Páscoa, Black Friday, Mães, Pais) precisam ser ajustadas por ano
            $datasMoveis = [
                2026 => [
                    'carnaval'      => "2026-02-16",
                    'pascoa'        => "2026-04-05",
                    'maes'          => "2026-05-10",
                    'pais'          => "2026-08-09",
                    'black-friday'  => "2026-11-27",
                    'cyber-monday'  => "2026-11-30",
                    'sexta-13-1'    => "2026-03-13",
                    'sexta-13-2'    => "2026-11-13",
                ],
                2027 => [
                    'carnaval'      => "2027-02-08",
                    'pascoa'        => "2027-03-28",
                    'maes'          => "2027-05-09",
                    'pais'          => "2027-08-08",
                    'black-friday'  => "2027-11-26",
                    'cyber-monday'  => "2027-11-29",
                    'sexta-13-1'    => "2027-08-13",
                    'sexta-13-2'    => null,
                ],
            ];
            $dm = $datasMoveis[$year] ?? [];
            
            $feriadosFixos = [
                // Feriados nacionais
                ['data' => "{$year}-01-01", 'nome' => 'Ano Novo', 'slug' => 'ano-novo', 'tipo' => 'national'],
                ['data' => "{$year}-04-21", 'nome' => 'Tiradentes', 'slug' => 'tiradentes', 'tipo' => 'national'],
                ['data' => "{$year}-05-01", 'nome' => 'Dia do Trabalho', 'slug' => 'dia-do-trabalho', 'tipo' => 'national'],
                ['data' => "{$year}-09-07", 'nome' => 'Independência do Brasil', 'slug' => 'independencia', 'tipo' => 'national'],
                ['data' => "{$year}-10-12", 'nome' => 'Nossa Senhora Aparecida', 'slug' => 'nossa-senhora-aparecida', 'tipo' => 'national'],
                ['data' => "{$year}-11-02", 'nome' => 'Finados', 'slug' => 'finados', 'tipo' => 'national'],
                ['data' => "{$year}-11-15", 'nome' => 'Proclamação da República', 'slug' => 'proclamacao-republica', 'tipo' => 'national'],
                ['data' => "{$year}-11-20", 'nome' => 'Consciência Negra', 'slug' => 'consciencia-negra', 'tipo' => 'national'],
                ['data' => "{$year}-12-25", 'nome' => 'Natal', 'slug' => 'natal', 'tipo' => 'national'],
                
                // Datas comerciais fixas (mesmo dia todo ano)
                ['data' => "{$year}-02-14", 'nome' => 'Dia de São Valentim', 'slug' => 'sao-valentim', 'tipo' => 'commercial'],
                ['data' => "{$year}-03-08", 'nome' => 'Dia Internacional da Mulher', 'slug' => 'dia-da-mulher', 'tipo' => 'commercial'],
                ['data' => "{$year}-03-17", 'nome' => 'Dia de São Patrício', 'slug' => 'sao-patricio', 'tipo' => 'commercial'],
                ['data' => "{$year}-04-01", 'nome' => 'Dia da Mentira', 'slug' => 'dia-da-mentira', 'tipo' => 'commercial'],
                ['data' => "{$year}-06-12", 'nome' => 'Dia dos Namorados', 'slug' => 'dia-dos-namorados', 'tipo' => 'commercial'],
                ['data' => "{$year}-06-24", 'nome' => 'São João', 'slug' => 'sao-joao', 'tipo' => 'commercial'],
                ['data' => "{$year}-09-15", 'nome' => 'Dia do Cliente', 'slug' => 'dia-do-cliente', 'tipo' => 'commercial'],
                ['data' => "{$year}-10-12", 'nome' => 'Dia das Crianças', 'slug' => 'dia-das-criancas', 'tipo' => 'commercial'],
                ['data' => "{$year}-10-31", 'nome' => 'Halloween', 'slug' => 'halloween', 'tipo' => 'commercial'],
                ['data' => "{$year}-12-24", 'nome' => 'Véspera de Natal', 'slug' => 'vespera-natal', 'tipo' => 'commercial'],
                ['data' => "{$year}-12-31", 'nome' => 'Véspera de Ano Novo', 'slug' => 'vespera-ano-novo', 'tipo' => 'commercial'],
            ];
            
            // Adiciona datas móveis se conhecidas para o ano
            if (!empty($dm['carnaval']))     $feriadosFixos[] = ['data' => $dm['carnaval'],     'nome' => 'Carnaval',          'slug' => 'carnaval',         'tipo' => 'commercial'];
            if (!empty($dm['pascoa']))       $feriadosFixos[] = ['data' => $dm['pascoa'],       'nome' => 'Páscoa',             'slug' => 'pascoa',           'tipo' => 'commercial'];
            if (!empty($dm['maes']))         $feriadosFixos[] = ['data' => $dm['maes'],         'nome' => 'Dia das Mães',       'slug' => 'dia-das-maes',     'tipo' => 'commercial'];
            if (!empty($dm['pais']))         $feriadosFixos[] = ['data' => $dm['pais'],         'nome' => 'Dia dos Pais',       'slug' => 'dia-dos-pais',     'tipo' => 'commercial'];
            if (!empty($dm['black-friday'])) $feriadosFixos[] = ['data' => $dm['black-friday'], 'nome' => 'Black Friday',       'slug' => 'black-friday',     'tipo' => 'commercial'];
            if (!empty($dm['cyber-monday'])) $feriadosFixos[] = ['data' => $dm['cyber-monday'], 'nome' => 'Cyber Monday',       'slug' => 'cyber-monday',     'tipo' => 'commercial'];
            if (!empty($dm['sexta-13-1']))   $feriadosFixos[] = ['data' => $dm['sexta-13-1'],   'nome' => 'Sexta-feira 13 (1ª)', 'slug' => 'sexta-13-1',       'tipo' => 'commercial'];
            if (!empty($dm['sexta-13-2']))   $feriadosFixos[] = ['data' => $dm['sexta-13-2'],   'nome' => 'Sexta-feira 13 (2ª)', 'slug' => 'sexta-13-2',       'tipo' => 'commercial'];
            
            $insFixo = db()->prepare("INSERT IGNORE INTO whatsapp_holidays_cache (ano, data, nome, slug, tipo) VALUES (?,?,?,?,?)");
            foreach ($feriadosFixos as $f) {
                $insFixo->execute([$year, $f['data'], $f['nome'], $f['slug'], $f['tipo']]);
            }
            
            $stmt = db()->prepare("SELECT data, nome, slug, tipo FROM whatsapp_holidays_cache WHERE ano = ? ORDER BY data ASC");
            $stmt->execute([$year]);
            ok(['holidays' => $stmt->fetchAll(), 'year' => $year]);
            break;
        }

        // ---------- WHATSAPP: PREVIEW (substitui variáveis com 1 cliente) ----------
        case 'whatsapp.preview': {
            require_auth();
            $b = json_body();
            $msg = (string)($b['mensagem'] ?? '');
            $clienteId = (int)($b['cliente_id'] ?? 0);

            // Carrega cfg
            $cfg = [];
            foreach (db()->query("SELECT chave, valor FROM whatsapp_config")->fetchAll() as $r) {
                $cfg[$r['chave']] = $r['valor'];
            }

            // Se não veio cliente_id, pega o primeiro com telefone para preview
            if ($clienteId <= 0) {
                $clienteId = (int)db()->query(
                    "SELECT id FROM clientes WHERE telefone IS NOT NULL AND telefone <> '' ORDER BY id ASC LIMIT 1"
                )->fetchColumn();
            }

            $cliente = null;
            if ($clienteId > 0) {
                $stmt = db()->prepare(
                    "SELECT c.id, c.nome, c.usuario, c.senha, c.telefone, c.notas, c.detalhes, c.data_vencimento
                     FROM clientes c WHERE c.id = ?"
                );
                $stmt->execute([$clienteId]);
                $cliente = $stmt->fetch();
                if ($cliente) {
                    $stmt = db()->prepare(
                        "SELECT cp.produto_id, cp.subcategoria_id, cp.valor,
                                p.nome AS produto_nome, s.nome AS sub_nome
                         FROM cliente_produtos cp
                         LEFT JOIN produtos p     ON p.id = cp.produto_id
                         LEFT JOIN subcategorias s ON s.id = cp.subcategoria_id
                         WHERE cp.cliente_id = ?"
                    );
                    $stmt->execute([$clienteId]);
                    $cliente['produtos'] = $stmt->fetchAll();
                }
            }

            // Renderizar
            $rendered = whatsapp_render_message($msg, $cliente, $cfg);
            ok(['rendered' => $rendered, 'cliente' => $cliente]);
            break;
        }

        // ---------- WHATSAPP: ENVIO DE TESTE ----------
        case 'whatsapp.test': {
            $me = require_auth();
            $b = json_body();
            $phone = normalize_phone((string)($b['phone'] ?? ''));
            $msg   = (string)($b['mensagem'] ?? '');
            if ($phone === '') fail('Telefone obrigatório');
            if (trim($msg) === '') fail('Mensagem obrigatória');

            $cfg = [];
            foreach (db()->query("SELECT chave, valor FROM whatsapp_config")->fetchAll() as $r) {
                $cfg[$r['chave']] = $r['valor'];
            }
            if (empty($cfg['wuzapi_url']) || empty($cfg['wuzapi_token'])) fail('Configure Wuzapi primeiro');

            $ch = curl_init($cfg['wuzapi_url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode(['Phone' => $phone, 'Body' => $msg]),
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Token: ' . $cfg['wuzapi_token'],
                ],
            ]);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);

            $okSent = ($resp !== false && $code >= 200 && $code < 300);
            db()->prepare(
                "INSERT INTO whatsapp_envios (template_id, cliente_id, telefone, mensagem_final, status, erro)
                 VALUES (NULL, NULL, ?, ?, ?, ?)"
            )->execute([$phone, $msg, $okSent ? 'test' : 'failed', $okSent ? null : ($err ?: ('HTTP ' . $code))]);
            log_action($me['id'], 'whatsapp.test', "phone={$phone} ok=" . ($okSent ? '1' : '0'));

            if (!$okSent) fail('Falha ao enviar: ' . ($err ?: ('HTTP ' . $code)));
            ok(['sent' => true]);
            break;
        }

        // ---------- PAGAMENTOS MERCADO PAGO: WEBHOOK ----------
        case 'mp.webhook': {
            // Webhook público (sem auth) - chamado pelo Mercado Pago
            $raw = file_get_contents('php://input');
            $data = json_decode($raw, true) ?: [];
            
            // MP envia diferentes eventos, mas o importante é 'payment'
            if (isset($data['type']) && $data['type'] === 'payment' && isset($data['data']['id'])) {
                $paymentId = (string)$data['data']['id'];
                $status = isset($data['data']['status']) ? strtolower((string)$data['data']['status']) : null;
                $cfg = load_whatsapp_config();
                $mpToken = $cfg['mp_access_token'] ?? '';
                $mpData = [];
                
                // Se não veio status no webhook, consultar na API do MP
                if (!$status) {
                    if ($mpToken) {
                        $mpData = mp_fetch_payment($paymentId, $mpToken);
                        $status = isset($mpData['status']) ? strtolower((string)$mpData['status']) : 'unknown';
                    }
                }
                
                // Atualizar no banco
                if ($status === 'approved') {
                    // Busca dados do pagamento e cliente antes de atualizar
                    $payInfo = db()->prepare("SELECT p.*, c.nome as cliente_nome, c.telefone as cliente_telefone, c.data_vencimento FROM pagamentos_mp p LEFT JOIN clientes c ON c.id = p.cliente_id WHERE p.payment_id = ?");
                    $payInfo->execute([$paymentId]);
                    $payRow = $payInfo->fetch(PDO::FETCH_ASSOC);
                    $isBotPayment = false;
                    $wasUpdated = false;

                    if ($payRow) {
                        $stmt = db()->prepare("UPDATE pagamentos_mp SET status = 'approved', pago_em = NOW() WHERE payment_id = ? AND status != 'approved'");
                        $stmt->execute([$paymentId]);
                        $wasUpdated = $stmt->rowCount() > 0;
                    } else {
                        if (!$mpData && $mpToken) {
                            $mpData = mp_fetch_payment($paymentId, $mpToken);
                        }
                        $botPay = register_bot_payment($mpData, $paymentId);
                        if ($botPay) {
                            $payRow = $botPay;
                            $isBotPayment = true;
                            $wasUpdated = true;
                        }
                    }
                    
                    if ($wasUpdated) {
                            // Marcar lead como convertido se existir
                            if ($payRow['cliente_telefone']) {
                                $digits = normalize_phone((string)$payRow['cliente_telefone']);
                                db()->prepare("UPDATE leads SET status = 'convertido' WHERE telefone = ?")->execute([$digits]);
                            }

                            // Log da atualização
                            db()->prepare("INSERT INTO logs (admin_id, acao, descricao) VALUES (0, 'mp.payment.approved', ?)")
                            ->execute(["Payment {$paymentId} aprovado via webhook"]);
                        
                        if ($payRow && $payRow['cliente_id'] && !$isBotPayment) {
                            // Renova vencimento do cliente em +1 mês (mantendo o dia, corrigindo fevereiro)
                            $currentVenc = $payRow['data_vencimento'];
                            if ($currentVenc) {
                                $novaData = next_due_date($currentVenc);
                                db()->prepare("UPDATE clientes SET data_vencimento = ? WHERE id = ?")
                                    ->execute([$novaData, $payRow['cliente_id']]);
                                $payRow['data_vencimento'] = $novaData;
                            }
                        }

                        $notifyPhone = normalize_phone((string)($cfg['mp_notification_phone'] ?? ''));
                        $vencInfo = $payRow['data_vencimento'] ?? null;
                        $msgAdmin = "✅ *Pagamento Aprovado!*\n\nCliente: {$payRow['cliente_nome']}\nValor: R$ " . number_format((float)$payRow['valor'], 2, ',', '.') . "\nVencimento: " . ($vencInfo ?: 'N/A') . "\n\nID MP: {$paymentId}";
                        send_wuzapi_text($cfg, $notifyPhone, $msgAdmin);

                        if ($isBotPayment) {
                            $msgCliente = "✅ Seu pagamento foi confirmado!\n\nValor: R$ " . number_format((float)$payRow['valor'], 2, ',', '.') . "\nVencimento: " . date('d/m/Y', strtotime((string)$payRow['data_vencimento'])) . "\n\nSeu cadastro foi adicionado ao painel da Tucanet.";
                            
                            // --- INTEGRAÇÃO SERVEX ---
                            // Tenta criar automaticamente o cliente no painel externo se for pagamento via BOT
                            $botPlanValue = (float)($payRow['bot_plan_value'] ?? 0);
                            $clienteNome = (string)($payRow['cliente_nome'] ?? 'Cliente WhatsApp');
                            
                            // Tabela de preços conforme informado pelo usuário
                            // Mensal: 30, 55, 75, 90, 100, 150
                            // Crédito: 40, 75, 105, 135, 160, 300, 1250
                            
                            $mensal_prices = [30.00, 55.00, 75.00, 90.00, 100.00, 150.00];
                            $credito_prices = [40.00, 105.00, 135.00, 160.00, 300.00, 1250.00]; // 75.00 omitido do crédito para priorizar mensal em caso de conflito
                            
                            $is_credito = in_array($botPlanValue, $credito_prices);
                            
                            // "2 meses é para o revenda de credito, mensal é por 1 mes"
                            $duration = $is_credito ? 60 : 30; 
                            
                            // Determinar max_users (logins)
                            $maxUsers = 1;
                            if ($botPlanValue == 30.00 || $botPlanValue == 40.00) $maxUsers = 10;
                            elseif ($botPlanValue == 55.00 || $botPlanValue == 75.00) $maxUsers = 20;
                            elseif ($botPlanValue == 75.00 || $botPlanValue == 105.00) $maxUsers = 30;
                            elseif ($botPlanValue == 90.00 || $botPlanValue == 135.00) $maxUsers = 40;
                            elseif ($botPlanValue == 100.00 || $botPlanValue == 160.00) $maxUsers = 50;
                            elseif ($botPlanValue == 150.00) $maxUsers = 9999; // Ilimitado
                            elseif ($botPlanValue == 300.00) $maxUsers = 100;
                            elseif ($botPlanValue == 1250.00) $maxUsers = 500;
                            
                            // Categoria 2 = "Revendedor" (ajustado conforme feedback de que existe a categoria)
                            $resellerCategoryId = (int)($cfg['servex_reseller_category_id'] ?? 2);

                            $servexResult = create_servex_client($cfg, [
                                'username' => normalize_phone((string)$payRow['cliente_telefone']),
                                'password' => '102030',
                                'name'     => $clienteNome,
                                'max_users' => $maxUsers,
                                'duration'  => $duration,
                                'category_ids' => [$resellerCategoryId]
                            ]);

                            if ($servexResult['success']) {
                                $msgCliente .= "\n\n🚀 *PAINEL LIBERADO!*\nLink: https://servex.ws\nUsuário: " . normalize_phone((string)$payRow['cliente_telefone']) . "\nSenha: 102030";
                            } else {
                                $msgCliente .= "\n\n⚠️ Ocorreu um pequeno atraso na criação automática do seu acesso. Um atendente já foi notificado e liberará manualmente em instantes!";
                            }

                            send_wuzapi_text($cfg, (string)($payRow['cliente_telefone'] ?? ''), $msgCliente);

                            // Enviar conversão para a Meta se houver ctwa_clid
                            if (!empty($payRow['ctwa_clid'])) {
                                send_meta_conversion($cfg, (string)$payRow['cliente_telefone'], (float)$payRow['valor'], $payRow['ctwa_clid']);
                            }
                        } else {
                            // Mesmo que não seja bot payment, tentamos buscar o ctwa_clid do lead original para marcar conversão
                            $leadPhone = normalize_phone((string)$payRow['cliente_telefone']);
                            $leadStmt = db()->prepare("SELECT ctwa_clid FROM leads WHERE telefone = ? LIMIT 1");
                            $leadStmt->execute([$leadPhone]);
                            $lead = $leadStmt->fetch();
                            if ($lead && !empty($lead['ctwa_clid'])) {
                                // Salva o ctwa_clid no pagamento para histórico
                                db()->prepare("UPDATE pagamentos_mp SET ctwa_clid = ? WHERE payment_id = ?")->execute([$lead['ctwa_clid'], $paymentId]);
                                send_meta_conversion($cfg, $leadPhone, (float)$payRow['valor'], $lead['ctwa_clid']);
                            }
                        }
                    }
                } else {
                    $stmt = db()->prepare("UPDATE pagamentos_mp SET status = ? WHERE payment_id = ?");
                    $stmt->execute([$status ?: 'unknown', $paymentId]);
                }
                
                ok(['received' => true, 'payment_id' => $paymentId, 'status' => $status]);
            }
            
            ok(['received' => true, 'ignored' => true]);
            break;
        }

        // ---------- PAGAMENTOS MERCADO PAGO: LISTAR ----------
        case 'mp.payments.list': {
            require_auth();
            $status = trim((string)($_GET['status'] ?? ''));
            $clienteId = (int)($_GET['cliente_id'] ?? 0);
            $from = trim((string)($_GET['from'] ?? ''));
            $to = trim((string)($_GET['to'] ?? ''));
            $limit = max(1, min((int)($_GET['limit'] ?? 200), 1000));
            
            $sql = "SELECT p.*, c.nome as cliente_nome 
                    FROM pagamentos_mp p 
                    LEFT JOIN clientes c ON c.id = p.cliente_id 
                    WHERE 1=1";
            $params = [];
            if ($status !== '') { $sql .= " AND p.status = ?"; $params[] = $status; }
            if ($clienteId > 0) { $sql .= " AND p.cliente_id = ?"; $params[] = $clienteId; }
            if ($from !== '') { $sql .= " AND p.enviado_em >= ?"; $params[] = $from . ' 00:00:00'; }
            if ($to !== '') { $sql .= " AND p.enviado_em <= ?"; $params[] = $to . ' 23:59:59'; }
            $sql .= " ORDER BY p.enviado_em DESC LIMIT " . (int)$limit;
            
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            ok(['payments' => $stmt->fetchAll()]);
            break;
        }

        // ---------- PAGAMENTOS: ATUALIZAR STATUS MANUAL ----------
        case 'mp.payments.update': {
            $me = require_auth();
            $b = json_body();
            $id = (int)($b['id'] ?? 0);
            $status = trim((string)($b['status'] ?? ''));
            
            if (!$id || !$status) fail('ID e status obrigatórios');
            if (!in_array($status, ['pending', 'approved', 'rejected', 'cancelled'])) fail('Status inválido');
            
            $stmt = db()->prepare("UPDATE pagamentos_mp SET status = ?, pago_em = CASE WHEN ? = 'approved' THEN NOW() ELSE pago_em END WHERE id = ?");
            $stmt->execute([$status, $status, $id]);
            
            log_action($me['id'], 'mp.payment.update', "id={$id} status={$status}");
            ok(['updated' => true]);
            break;
        }

        default:
            fail('Ação desconhecida: ' . $action, 404);
    }
} catch (PDOException $e) {
    fail('Erro no banco: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    fail('Erro interno: ' . $e->getMessage(), 500);
}
