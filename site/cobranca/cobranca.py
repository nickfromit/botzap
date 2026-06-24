"""
Tucanet — Cobrança / Mensagens automáticas via WhatsApp (Wuzapi)
================================================================

Refatoração:
- Conecta no banco MySQL principal do Tucanet (não mais API externa).
- Os templates, filtros e gatilhos são gerenciados pelo painel administrativo
  (tabela `whatsapp_templates`).
- Substitui variáveis no template e envia via Wuzapi.
- Histórico em `whatsapp_envios` evita reenvios duplicados no mesmo dia.

Uso:
    python cobranca.py            # roda os templates automáticos do dia
    python cobranca.py --dry-run  # não envia, apenas mostra o que enviaria
    python cobranca.py --template 5  # roda apenas o template id=5 (manual)

Cron (rodar uma vez por dia, manhã):
    0 9 * * *  cd /opt/tucanet && /usr/bin/python3 cobranca.py >> cobranca.log 2>&1
"""

import argparse
import json
import os
import random
import re
import sys
import time
import unicodedata
from datetime import date, datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path
from typing import Dict, List, Optional, Tuple

import requests

try:
    import pymysql
    from pymysql.cursors import DictCursor
except ImportError:
    print("ERRO: pacote pymysql não instalado. Rode: pip install -r requirements.txt")
    sys.exit(1)


# ---------------------------------------------------------------------------
# Configuração via .env (ou variáveis de ambiente)
# ---------------------------------------------------------------------------
def load_env() -> None:
    env_path = Path(__file__).parent / ".env"
    if not env_path.exists():
        return
    for line in env_path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        os.environ.setdefault(k.strip(), v.strip().strip('"').strip("'"))


load_env()

DB_HOST = os.getenv("DB_HOST", "localhost")
DB_PORT = int(os.getenv("DB_PORT", "3306"))
DB_USER = os.getenv("DB_USER", "")
DB_PASS = os.getenv("DB_PASS", "")
DB_NAME = os.getenv("DB_NAME", "u933539861_tucanet")
DB_SOCKET = os.getenv("DB_SOCKET", "")  # ex: /var/run/mysqld/mysqld.sock

BRASILAPI_URL = "https://brasilapi.com.br/api/feriados/v1"


# ---------------------------------------------------------------------------
# DB helpers
# ---------------------------------------------------------------------------
def db_connect():
    if not DB_USER:
        print("ERRO: variáveis de ambiente DB_USER/DB_PASS não definidas.")
        print("Crie o arquivo .env (veja .env.example).")
        sys.exit(1)
    
    # Na Hostinger compartilhada, usar Unix socket em vez de TCP
    if DB_SOCKET:
        return pymysql.connect(
            unix_socket=DB_SOCKET, user=DB_USER, password=DB_PASS,
            database=DB_NAME, charset="utf8mb4", cursorclass=DictCursor, autocommit=True,
        )
    
    return pymysql.connect(
        host=DB_HOST, port=DB_PORT, user=DB_USER, password=DB_PASS,
        database=DB_NAME, charset="utf8mb4", cursorclass=DictCursor, autocommit=True,
    )


def get_config(conn) -> dict:
    with conn.cursor() as cur:
        cur.execute("SELECT chave, valor FROM whatsapp_config")
        return {r["chave"]: r["valor"] for r in cur.fetchall()}


# ---------------------------------------------------------------------------
# Feriados (BrasilAPI + cache local)
# ---------------------------------------------------------------------------
def slugify(s: str) -> str:
    s = unicodedata.normalize("NFKD", s).encode("ascii", "ignore").decode("ascii")
    s = re.sub(r"[^a-zA-Z0-9]+", "-", s).strip("-").lower()
    return s


def sync_holidays(conn, year: int) -> None:
    """Busca feriados do ano na BrasilAPI e popula o cache. Idempotente."""
    with conn.cursor() as cur:
        cur.execute("SELECT COUNT(*) AS n FROM whatsapp_holidays_cache WHERE ano = %s", (year,))
        if cur.fetchone()["n"] > 0:
            return
    try:
        r = requests.get(f"{BRASILAPI_URL}/{year}", timeout=15)
        r.raise_for_status()
        items = r.json()
    except Exception as e:
        print(f"  ! Falha ao buscar feriados {year}: {e}")
        return
    with conn.cursor() as cur:
        for it in items:
            slug = slugify(it.get("name", ""))
            cur.execute(
                "INSERT IGNORE INTO whatsapp_holidays_cache (ano, data, nome, slug, tipo) VALUES (%s,%s,%s,%s,%s)",
                (year, it.get("date"), it.get("name"), slug, it.get("type")),
            )
    print(f"  ✓ Feriados {year} sincronizados ({len(items)})")


def holiday_today(conn, today: date) -> Optional[dict]:
    with conn.cursor() as cur:
        cur.execute("SELECT slug, nome FROM whatsapp_holidays_cache WHERE data = %s LIMIT 1", (today,))
        return cur.fetchone()


# ---------------------------------------------------------------------------
# Carregar clientes (com produtos/subcategorias agregados)
# ---------------------------------------------------------------------------
def load_clients(conn) -> List[dict]:
    with conn.cursor() as cur:
        cur.execute("""
            SELECT id, nome, usuario, senha, telefone, notas, detalhes,
                   data_vencimento, criado_em
            FROM clientes
            ORDER BY id ASC
        """)
        clients = cur.fetchall()

        cur.execute("""
            SELECT cp.cliente_id, cp.produto_id, cp.subcategoria_id, cp.valor,
                   p.nome AS produto_nome, s.nome AS sub_nome
            FROM cliente_produtos cp
            LEFT JOIN produtos p     ON p.id = cp.produto_id
            LEFT JOIN subcategorias s ON s.id = cp.subcategoria_id
            ORDER BY cp.id ASC
        """)
        prods_rows = cur.fetchall()

    by_client: dict[int, list[dict]] = {}
    for r in prods_rows:
        by_client.setdefault(r["cliente_id"], []).append(r)

    today = date.today()
    for c in clients:
        c["produtos"] = by_client.get(c["id"], [])
        # status calculado
        dv = c.get("data_vencimento")
        if not dv:
            c["status"] = "no_date"
            c["dias_avencer"] = None
        else:
            delta = (dv - today).days
            c["dias_avencer"] = delta
            if delta < 0:
                c["status"] = "expired"
            elif delta <= 7:
                c["status"] = "near"
            else:
                c["status"] = "active"
        # marcador de suspenso (campo livre `detalhes`)
        c["suspenso"] = bool(c.get("detalhes") and "suspenso" in str(c["detalhes"]).lower())
    return clients


# ---------------------------------------------------------------------------
# Filtros e gatilhos
# ---------------------------------------------------------------------------
def passes_filters(client: dict, filtros: dict) -> bool:
    # Telefone obrigatório (default: True)
    if filtros.get("telefone_obrigatorio", True) and not (client.get("telefone") or "").strip():
        return False
    # Suspensos
    if not filtros.get("incluir_suspensos", False) and client.get("suspenso"):
        return False
    # Status
    statuses = filtros.get("status") or []
    if statuses and client["status"] not in statuses:
        return False
    # Produtos
    pids = filtros.get("produto_ids") or []
    if pids:
        client_pids = {p["produto_id"] for p in client["produtos"] if p.get("produto_id")}
        if not (set(pids) & client_pids):
            return False
    # Subcategorias
    sids = filtros.get("subcategoria_ids") or []
    if sids:
        client_sids = {p["subcategoria_id"] for p in client["produtos"] if p.get("subcategoria_id")}
        if not (set(sids) & client_sids):
            return False
    return True


def trigger_matches(template: dict, today: date, todays_holiday: Optional[dict]) -> bool:
    """Verifica se o gatilho do template dispara HOJE."""
    tipo = template["tipo"]
    g = template.get("gatilho") or {}

    if tipo == "manual":
        return False  # só dispara via --template <id>

    if tipo == "promo":
        # data: "YYYY-MM-DD"
        d = g.get("data")
        return bool(d and str(d) == today.isoformat())

    if tipo == "holiday":
        if not todays_holiday:
            return False
        slug = g.get("feriado_slug")
        if slug:
            return slug == todays_holiday["slug"]
        # fallback: data fixa MM-DD
        df = g.get("data_fixa")
        return bool(df and today.strftime("%m-%d") == df)

    # days_before / due_date avaliam por cliente, não global
    return True


def client_trigger_matches(template: dict, client: dict) -> bool:
    """Para gatilhos que dependem do cliente (vencimento)."""
    tipo = template["tipo"]
    if tipo == "days_before":
        dias = int((template.get("gatilho") or {}).get("dias", 0))
        return client.get("dias_avencer") == dias
    if tipo == "due_date":
        return client.get("dias_avencer") == 0
    return True  # holiday/promo/manual já filtrados antes


# ---------------------------------------------------------------------------
# Renderização de variáveis
# ---------------------------------------------------------------------------
def fmt_currency(v) -> str:
    if v is None:
        return "—"
    try:
        n = float(v) if not isinstance(v, Decimal) else float(v)
    except Exception:
        return "—"
    return f"R$ {n:,.2f}".replace(",", "X").replace(".", ",").replace("X", ".")


def fmt_date(d) -> str:
    if not d:
        return "—"
    if isinstance(d, str):
        try:
            d = datetime.strptime(d[:10], "%Y-%m-%d").date()
        except Exception:
            return d
    return d.strftime("%d/%m/%Y")


def render_message(template_text: str, client: dict, cfg: dict, pagamento_mp: Optional[dict] = None) -> str:
    prods = client.get("produtos", [])
    # produto principal = primeiro; nomes únicos juntados em " + "
    seen = set()
    prod_names = []
    sub_names = []
    for p in prods:
        nm = p.get("produto_nome") or ""
        if nm and nm not in seen:
            seen.add(nm)
            prod_names.append(nm)
        if p.get("sub_nome"):
            sub_names.append(p["sub_nome"])
    total = sum((float(p["valor"]) for p in prods if p.get("valor") is not None), 0.0)

    vars_ = {
        "nome":         client.get("nome") or "",
        "usuario":      client.get("usuario") or "",
        "senha":        client.get("senha") or "",
        "telefone":     client.get("telefone") or "",
        "produto":      " + ".join(prod_names) if prod_names else "—",
        "subcategoria": ", ".join(sub_names) if sub_names else "—",
        "valor":        fmt_currency(total) if total > 0 else "—",
        "vencimento":   fmt_date(client.get("data_vencimento")),
        "dias_avencer": "" if client.get("dias_avencer") is None else str(client["dias_avencer"]),
        "detalhes":     client.get("detalhes") or "",
        "notas":        client.get("notas") or "",
        "pix_chave":    cfg.get("pix_chave", ""),
        "pix_nome":     cfg.get("pix_nome", ""),
        "pix_banco":    cfg.get("pix_banco", ""),
        # Mercado Pago (se houver pagamento)
        "mp_valor":     fmt_currency(pagamento_mp["valor"]) if pagamento_mp else "—",
        "mp_link":      pagamento_mp.get("ticket_url", "") if pagamento_mp else "",
        "mp_copia_cola": pagamento_mp.get("qr_code", "") if pagamento_mp else "",
        "mp_id":        pagamento_mp.get("payment_id", "") if pagamento_mp else "",
    }

    def repl(m):
        key = m.group(1).strip().lower()
        return str(vars_.get(key, m.group(0)))

    return re.sub(r"\{([a-zA-Z_]+)\}", repl, template_text)


# ---------------------------------------------------------------------------
# Wuzapi
# ---------------------------------------------------------------------------
def send_via_wuzapi(cfg: dict, phone: str, body: str) -> Tuple[bool, str]:
    url = cfg.get("wuzapi_url", "").strip()
    token = cfg.get("wuzapi_token", "").strip()
    if not url or not token:
        return False, "wuzapi_url/token não configurados"
    headers = {"Token": token, "Content-Type": "application/json"}
    try:
        r = requests.post(url, json={"Phone": phone, "Body": body}, headers=headers, timeout=20)
        r.raise_for_status()
        return True, ""
    except Exception as e:
        return False, str(e)


def send_image_via_wuzapi(cfg: dict, phone: str, image_base64: str, caption: str = "") -> Tuple[bool, str]:
    """Envia imagem em base64 via Wuzapi."""
    url = cfg.get("wuzapi_url", "").replace("/chat/send/text", "/chat/send/image")
    token = cfg.get("wuzapi_token", "").strip()
    if not url or not token:
        return False, "wuzapi_url/token não configurados"
    headers = {"Token": token, "Content-Type": "application/json"}
    try:
        if not image_base64.startswith("data:"):
            image_base64 = "data:image/png;base64," + image_base64
        r = requests.post(url, json={"Phone": phone, "Image": image_base64, "Caption": caption}, headers=headers, timeout=30)
        r.raise_for_status()
        return True, ""
    except Exception as e:
        return False, str(e)


# ---------------------------------------------------------------------------
# Mercado Pago
# ---------------------------------------------------------------------------
def gerar_pagamento_mp(cfg: dict, cliente: dict, conn) -> Optional[dict]:
    """Gera pagamento MP e retorna dados para envio. Salva no banco."""
    mp_token = cfg.get("mp_access_token", "").strip()
    if not mp_token:
        return None
    
    # Calcular valor total do cliente (deduplificado por produto_id)
    prods = cliente.get("produtos", [])
    seen_ids = set()
    valor = 0.0
    for p in prods:
        pid = p.get("produto_id")
        if pid in seen_ids:
            continue
        seen_ids.add(pid)
        if p.get("valor"):
            valor += float(p["valor"])
    if valor <= 0:
        return None
    
    nomes_prod = [p["nome"] for p in prods if p.get("nome")]
    desc_prod = " + ".join(nomes_prod) if nomes_prod else "Plano"
    descricao = f"Tucanet - {desc_prod}"[:254]
    ref_ext = f"TUCANET_{cliente['id']}_{int(time.time())}"
    idem_key = ref_ext  # único por chamada

    # Criar pagamento no MP
    url = "https://api.mercadopago.com/v1/payments"
    headers = {
        "Authorization": f"Bearer {mp_token}",
        "Content-Type": "application/json",
        "X-Idempotency-Key": idem_key,
    }
    expires_at = (datetime.now(timezone.utc) + timedelta(days=7)).strftime("%Y-%m-%dT%H:%M:%S.000-03:00")
    payload = {
        "transaction_amount": float(valor),
        "description": descricao,
        "payment_method_id": "pix",
        "external_reference": ref_ext,
        "date_of_expiration": expires_at,
        "notification_url": cfg.get("mp_webhook_url", ""),
        "payer": {
            "email": f"cliente{cliente['id']}@noreply.tucanet.site",
            "first_name": (cliente.get("nome") or "Cliente")[:30],
        },
    }
    
    try:
        r = requests.post(url, json=payload, headers=headers, timeout=20)
        if not r.ok:
            print(f"    ! Erro MP {r.status_code}: {r.text[:300]}")
            return None
        data = r.json()
        
        payment_id = str(data.get("id"))
        point = data.get("point_of_interaction", {})
        trx = point.get("transaction_data", {})
        
        result = {
            "payment_id": payment_id,
            "qr_code": trx.get("qr_code"),  # copia e cola
            "qr_code_base64": trx.get("qr_code_base64"),
            "ticket_url": trx.get("ticket_url"),
            "valor": valor,
            "status": data.get("status", "pending")
        }
        
        # Salvar no banco
        try:
            conn.ping(reconnect=True)
        except Exception:
            pass

        with conn.cursor() as cur:
            cur.execute("""
                INSERT INTO pagamentos_mp 
                (cliente_id, payment_id, status, valor, descricao, qr_code_base64, qr_code, ticket_url, mp_response)
                VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s)
            """, (
                cliente["id"], payment_id, result["status"], valor, descricao,
                result["qr_code_base64"], result["qr_code"], result["ticket_url"],
                json.dumps(data)
            ))
        
        return result
    except Exception as e:
        print(f"    ! Erro MP: {e}")
        return None


def get_pagamento_pendente(conn, cliente_id: int) -> Optional[dict]:
    """Busca pagamento pendente existente do cliente (para não criar duplicado)."""
    try:
        conn.ping(reconnect=True)
    except Exception:
        pass

    with conn.cursor() as cur:
        cur.execute("""
            SELECT payment_id, qr_code_base64, qr_code, ticket_url, valor 
            FROM pagamentos_mp 
            WHERE cliente_id = %s AND status = 'pending'
              AND enviado_em > DATE_SUB(NOW(), INTERVAL 7 DAY)
            ORDER BY enviado_em DESC LIMIT 1
        """, (cliente_id,))
        row = cur.fetchone()
        if row:
            return {
                "payment_id": row["payment_id"],
                "qr_code_base64": row["qr_code_base64"],
                "qr_code": row["qr_code"],
                "ticket_url": row["ticket_url"],
                "valor": float(row["valor"])
            }
        return None


# ---------------------------------------------------------------------------
# Dedup
# ---------------------------------------------------------------------------
def already_sent_today(conn, template_id: int, client_id: int) -> bool:
    try:
        conn.ping(reconnect=True)
    except Exception:
        pass

    with conn.cursor() as cur:
        cur.execute(
            "SELECT 1 FROM whatsapp_envios "
            "WHERE template_id=%s AND cliente_id=%s AND status IN ('sent','test') "
            "AND DATE(enviado_em) = CURDATE() LIMIT 1",
            (template_id, client_id),
        )
        return cur.fetchone() is not None


def log_envio(conn, template_id, client_id, phone, msg, status, erro=""):
    try:
        conn.ping(reconnect=True)
    except Exception:
        pass

    with conn.cursor() as cur:
        cur.execute(
            "INSERT INTO whatsapp_envios "
            "(template_id, cliente_id, telefone, mensagem_final, status, erro) "
            "VALUES (%s,%s,%s,%s,%s,%s)",
            (template_id, client_id, phone, msg, status, erro or None),
        )


# ---------------------------------------------------------------------------
# Loop principal
# ---------------------------------------------------------------------------
def run(dry_run: bool = False, only_template: Optional[int] = None) -> None:
    print(f"=== Tucanet WhatsApp Runner — {datetime.now().isoformat(timespec='seconds')} ===")
    if dry_run:
        print("(modo DRY-RUN — nada será enviado)")

    conn = db_connect()
    cfg = get_config(conn)

    # Cron desativado?
    if only_template is None and cfg.get("cron_ativo", "1") != "1":
        print("Cron desativado nas configurações. Saindo.")
        return

    today = date.today()
    sync_holidays(conn, today.year)
    th = holiday_today(conn, today)
    if th:
        print(f"Hoje é feriado: {th['nome']} (slug={th['slug']})")

    # Carregar templates
    with conn.cursor() as cur:
        if only_template:
            cur.execute("SELECT * FROM whatsapp_templates WHERE id = %s", (only_template,))
        else:
            cur.execute("SELECT * FROM whatsapp_templates WHERE ativo = 1 ORDER BY id ASC")
        templates = cur.fetchall()

    if not templates:
        print("Nenhum template para executar.")
        return

    # Decodificar JSON
    for t in templates:
        try:
            t["gatilho"] = json.loads(t["gatilho"] or "{}")
            t["filtros"] = json.loads(t["filtros"] or "{}")
        except Exception:
            t["gatilho"] = {}
            t["filtros"] = {}

    clients = load_clients(conn)
    print(f"Clientes carregados: {len(clients)}")

    delay_min = float(cfg.get("delay_min", "30"))
    delay_max = float(cfg.get("delay_max", "90"))

    total_sent = total_failed = total_skipped = 0

    for tpl in templates:
        # Gatilho global
        if only_template is None and not trigger_matches(tpl, today, th):
            continue

        print(f"\n→ Template #{tpl['id']} '{tpl['nome']}' (tipo={tpl['tipo']})")
        targets = []
        for c in clients:
            if not passes_filters(c, tpl["filtros"]):
                continue
            # Sempre aplicar filtro de gatilho por cliente (days_before, due_date)
            if not client_trigger_matches(tpl, c):
                continue
            targets.append(c)

        print(f"  destinatários: {len(targets)}")
        if not targets:
            continue

        for c in targets:
            phone = (c.get("telefone") or "").strip().lstrip("+")
            if not phone:
                continue

            try:
                conn.ping(reconnect=True)
            except Exception:
                pass

            # if not dry_run and already_sent_today(conn, tpl["id"], c["id"]):
            #     total_skipped += 1
            #     continue

            # Gerar pagamento MP se template permitir
            pagamento_mp = None
            gera_mp = tpl.get("gerar_pagamento_mp") or tpl["filtros"].get("gerar_pagamento_mp")
            print(f"      [MP] gera_mp={gera_mp!r}")
            if gera_mp:
                prods_v = c.get("produtos", [])
                _seen = set()
                valor_v = sum(float(p["valor"]) for p in prods_v if p.get("valor") and p.get("produto_id") not in _seen and not _seen.add(p.get("produto_id")))
                token_v = bool(cfg.get("mp_access_token", "").strip())
                print(f"      [MP] valor={valor_v} token={'OK' if token_v else 'VAZIO'}")
                # Tenta reutilizar pagamento pendente (só se valor igual)
                _pendente = get_pagamento_pendente(conn, c["id"])
                if _pendente and abs(float(_pendente.get("valor", 0)) - valor_v) < 0.01:
                    pagamento_mp = _pendente
                    print(f"      [MP] pendente=SIM id={_pendente.get('payment_id','?')}")
                else:
                    print(f"      [MP] pendente=NAO (valor diferente ou inexistente)")
                if not pagamento_mp and not dry_run:
                    pagamento_mp = gerar_pagamento_mp(cfg, c, conn)
                    print(f"      [MP] gerou={'SIM id=' + str(pagamento_mp.get('payment_id','?')) if pagamento_mp else 'FALHOU'}")
                if pagamento_mp:
                    print(f"      💰 Pagamento MP: {pagamento_mp.get('payment_id', 'novo')}")

            msg = render_message(tpl["mensagem"], c, cfg, pagamento_mp)

            if dry_run:
                print(f"    [DRY] → {c['nome']} ({phone})")
                continue

            # Enviar mensagem de texto
            ok, err = send_via_wuzapi(cfg, phone, msg)
            if ok:
                log_envio(conn, tpl["id"], c["id"], phone, msg, "sent")
                total_sent += 1
                print(f"    ✓ {c['nome']} ({phone})")
                
                # Enviar QR code como imagem se houver pagamento
                if pagamento_mp and pagamento_mp.get("qr_code_base64"):
                    caption = f"PIX - {c.get('nome', 'Cliente')}\nCopia e cola:\n{pagamento_mp.get('qr_code', '')}" if pagamento_mp.get("qr_code") else ""
                    ok_img, err_img = send_image_via_wuzapi(cfg, phone, pagamento_mp["qr_code_base64"], caption)
                    if ok_img:
                        print(f"      📷 QR enviado")
                        time.sleep(random.uniform(2, 5))  # delay menor entre msg e imagem
                    else:
                        print(f"      ! Falha QR: {err_img}")
            else:
                log_envio(conn, tpl["id"], c["id"], phone, msg, "failed", err)
                total_failed += 1
                print(f"    ✗ {c['nome']}: {err}")

            time.sleep(random.uniform(delay_min, delay_max))

    print(f"\n=== Resumo: enviados={total_sent}  falhas={total_failed}  pulados(dedup)={total_skipped} ===")
    conn.close()


# ---------------------------------------------------------------------------
# CLI
# ---------------------------------------------------------------------------
def parse_args():
    p = argparse.ArgumentParser(description="Tucanet WhatsApp runner")
    p.add_argument("--dry-run", action="store_true", help="não envia, apenas simula")
    p.add_argument("--template", type=int, default=None,
                   help="executa apenas o template com este ID (ignora gatilho — usado p/ envio manual)")
    return p.parse_args()


class _Tee:
    """Escreve stdout/stderr simultaneamente no terminal e num arquivo de log."""
    def __init__(self, *files):
        self.files = files
    def write(self, obj):
        for f in self.files:
            try:
                f.write(obj)
                f.flush()
            except Exception:
                pass
    def flush(self):
        for f in self.files:
            try:
                f.flush()
            except Exception:
                pass
    def isatty(self):
        return False


if __name__ == "__main__":
    args = parse_args()
    log_path = Path(__file__).parent / "cobranca.log"
    _log_file = open(log_path, "a", encoding="utf-8")
    sys.stdout = _Tee(sys.__stdout__, _log_file)
    sys.stderr = _Tee(sys.__stderr__, _log_file)
    try:
        run(dry_run=args.dry_run, only_template=args.template)
    except KeyboardInterrupt:
        print("\nInterrompido.")
        sys.exit(130)
    finally:
        _log_file.close()
