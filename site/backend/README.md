# Backend — Painel Tucanet

API PHP + MySQL/MariaDB para o `painel.html`.

## Requisitos

- PHP 7.4+ (recomendado 8.x) com extensões `pdo_mysql` e `json`
- MySQL 5.7+ ou MariaDB 10.3+

## Setup local (XAMPP / Laragon / WAMP)

1. **Importar o banco**
   - Abra o phpMyAdmin
   - Importe o arquivo `../tucanet_painel.sql`
   - Isso cria o banco `tucanet_painel` com as tabelas `admins`, `clientes`, `logs` e já popula os ~86 clientes migrados.

2. **Configurar credenciais**
   - Edite `config.php` e ajuste `user` / `pass` do MySQL.

3. **Servir os arquivos**
   - Copie a pasta `tucanet/` inteira para `htdocs/` (XAMPP) ou equivalente.
   - Acesse: `http://localhost/tucanet/painel.html`

## Setup em hosting (ex.: Hostinger)

1. Crie o banco pelo hPanel e importe `tucanet_painel.sql`.
2. Edite `config.php` com as credenciais reais (host costuma ser `localhost`).
3. Faça upload da pasta `tucanet/` para `public_html/`.
4. Acesse `https://seudominio.com/tucanet/painel.html`.

## Credenciais padrão

- Usuário: `admin`
- Senha: `admin123`

**Troque a senha pelo painel assim que entrar.**

## Endpoints

Todos em `backend/api.php?action=...` (retornam JSON).

| Ação | Método | Body / Query |
|---|---|---|
| `login` | POST | `{usuario, senha}` |
| `logout` | POST | — |
| `me` | GET | — |
| `clients.list` | GET | `?q=busca&status=all\|active\|near\|expired\|no_date` |
| `clients.save` | POST | `{id?, nome, usuario?, senha?, telefone?, produto?, valor?, detalhes?, data_vencimento?}` |
| `clients.delete` | POST | `{id}` |
| `password.change` | POST | `{current, new}` |

## Segurança

- Senhas com SHA-256 (simples; em produção prefira `password_hash`/`bcrypt`)
- Sessões com cookie `HttpOnly` + `SameSite=Lax`
- Queries 100% via prepared statements (PDO)
- CORS liberado em dev (`*`) — em produção defina a origem exata em `config.php`
