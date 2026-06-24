# Wuzapi Bot Node (Express)

Bot simples que responde "ok" quando recebe a mensagem "#teste" via webhook do Wuzapi.

## 1) Configuração

- Copie `.env.example` para `.env` e ajuste:
  - `WUZAPI_BASE_URL`: URL do seu Wuzapi (ex.: http://127.0.0.1:8080)
  - `WUZAPI_TOKEN`: Token do usuário (header `Token` nas requisições)
  - `PORT`: Porta do servidor Express (padrão 3000)
  - `WEBHOOK_HMAC_KEY` (opcional): se você configurar HMAC no Wuzapi, coloque a mesma chave aqui para validação

## 2) Instalação

```bash
npm install
npm start
```

O servidor sobe em `http://localhost:3000` (ou na porta definida).

## 3) Expor e configurar o webhook no Wuzapi

- Aponte o webhook do Wuzapi para `http(s)://SEU_HOST:PORT/webhook`.
- Defina os eventos a assinar na conexão (`Message` pelo menos):

```bash
curl -s -X POST -H "Token: $WUZAPI_TOKEN" -H "Content-Type: application/json" \
  --data '{"Subscribe":["Message"],"Immediate":false}' \
  "$WUZAPI_BASE_URL/session/connect"
```

- Configure o webhook URL:

```bash
curl -s -X POST -H "Token: $WUZAPI_TOKEN" -H 'Content-Type: application/json' \
  --data '{"webhookURL":"https://SEU_HOST/webhook"}' \
  "$WUZAPI_BASE_URL/webhook"
```

- (Opcional) Assinatura HMAC:

```bash
curl -s -X POST -H "Authorization: $WUZAPI_TOKEN" -H 'Content-Type: application/json' \
  --data '{"hmac_key":"CHAVE_MIN_32_CARACTERES"}' \
  "$WUZAPI_BASE_URL/session/hmac/config"
```

## 4) Como funciona

- Suporta os dois formatos de webhook do Wuzapi:
  - `application/x-www-form-urlencoded` com `jsonData={...}`
  - `application/json` contendo o JSON completo
- Quando recebe `type=Message` e o texto `#teste`, envia `ok` para o mesmo número via `/chat/send/text`.

## 5) Deploy rápido no Ubuntu (PM2)

```bash
# Instalar Node.js 20 LTS (se necessário)
curl -fsSL https://deb.nodesource.com/setup_20.x | sudo -E bash -
sudo apt-get install -y nodejs

# Dentro da pasta do projeto
npm ci || npm install

# Instalar PM2 global
sudo npm i -g pm2

# Criar arquivo .env (edite os valores)
cp .env.example .env && nano .env

# Iniciar com PM2
pm2 start src/server.js --name wuzapi-bot
pm2 save
pm2 startup
```

Certifique-se de liberar a porta no firewall e apontar o webhook do Wuzapi para `https://seu-dominio/webhook` (de preferência atrás de um Nginx com TLS).
