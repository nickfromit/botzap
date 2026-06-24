import express from 'express';
import dotenv from 'dotenv';
import axios from 'axios';
import crypto from 'crypto';
import fs from 'fs';
import path from 'path';
import mysql from 'mysql2/promise';
import { GoogleGenerativeAI } from '@google/generative-ai';
import { fileURLToPath } from 'url';

// __dirname não existe nativamente em ES Modules, então recriamos aqui
const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

dotenv.config();

// Configuração do Banco de Dados (integrado com o site)
const dbHost = process.env.DB_HOST || '193.203.175.224'; // IP remoto da Hostinger

const dbConfig = {
  host: dbHost,
  user: process.env.DB_USER || 'u933539861_tucanet',
  password: process.env.DB_PASSWORD || 'Fracter@20987?',
  database: process.env.DB_NAME || 'u933539861_tucanet',
  port: process.env.DB_PORT || 3306,
  waitForConnections: true,
  connectionLimit: 10,
  maxIdle: 10, // max idle connections, the default value is the same as `connectionLimit`
  idleTimeout: 60000, // idle connections timeout, in milliseconds, the default value 60000
  queueLimit: 0,
  enableKeepAlive: true,
  keepAliveInitialDelay: 10000,
  connectTimeout: 20000 // 20 segundos para timeout de conexão remota
};

const pool = mysql.createPool(dbConfig);

// Função para garantir que as tabelas necessárias existam
async function ensureTables() {
  try {
    console.log(`[MySQL] Tentando conectar ao host: ${dbHost}...`);
    // Teste de conexão simples
    const connection = await pool.getConnection();
    console.log('[MySQL] Conexão estabelecida com sucesso.');
    connection.release();

    console.log('[MySQL] Verificando tabelas...');
    await pool.query(`
      CREATE TABLE IF NOT EXISTS \`leads\` (
        \`id\` int(11) NOT NULL AUTO_INCREMENT,
        \`telefone\` varchar(30) NOT NULL,
        \`nome\` varchar(150) DEFAULT NULL,
        \`status\` varchar(50) DEFAULT 'novo',
        \`ctwa_clid\` varchar(255) DEFAULT NULL,
        \`ultima_mensagem\` text DEFAULT NULL,
        \`ultima_interacao\` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        \`follow_up_15m\` tinyint(1) DEFAULT 0,
        \`follow_up_24h\` tinyint(1) DEFAULT 0,
        \`follow_up_3d\` tinyint(1) DEFAULT 0,
        \`criado_em\` timestamp NULL DEFAULT current_timestamp(),
        PRIMARY KEY (\`id\`),
        UNIQUE KEY \`telefone\` (\`telefone\`)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    `);
    console.log('[MySQL] Tabelas verificadas/criadas com sucesso.');
  } catch (err) {
    console.error('[MySQL] Erro ao verificar/criar tabelas:', err.message);
  }
}

ensureTables();

const genAI = new GoogleGenerativeAI(process.env.GEMINI_API_KEY || '');

// Funções para Gestão de Leads no MySQL
async function saveOrUpdateLead(phone, text, name = null, ctwaClid = null) {
  try {
    const digits = phone.replace(/\D/g, '');
    if (!digits) {
      console.log('[MySQL] Tentativa de salvar lead sem telefone válido.');
      return;
    }

    console.log(`[MySQL] Processando lead ${digits}...`);

    // Se o lead já é cliente, não precisamos tratar como lead frio
    const [clients] = await pool.query("SELECT id FROM clientes WHERE telefone LIKE ?", [`%${digits}%`]);
    if (clients.length > 0) {
      console.log(`[MySQL] Telefone ${digits} já é um cliente ativo. Pulando salvamento de lead.`);
      return;
    }

    const [rows] = await pool.query("SELECT id, status, ctwa_clid FROM leads WHERE telefone = ?", [digits]);
    
    if (rows.length > 0) {
      // Atualiza lead existente
      console.log(`[MySQL] Lead existente encontrado (${digits}). Atualizando interações...`);
      const updateFields = ["ultima_mensagem = ?", "ultima_interacao = NOW()", "follow_up_15m = 0", "follow_up_24h = 0", "follow_up_3d = 0"];
      const params = [text.slice(0, 500)];
      
      if (ctwaClid && !rows[0].ctwa_clid) {
        updateFields.push("ctwa_clid = ?");
        params.push(ctwaClid);
      }
      
      params.push(rows[0].id);
      
      await pool.query(
        `UPDATE leads SET ${updateFields.join(", ")} WHERE id = ?`,
        params
      );
      console.log(`[MySQL] Lead ${digits} atualizado com sucesso.`);
    } else {
      // Cria novo lead
      console.log(`[MySQL] Criando novo lead para ${digits}...`);
      await pool.query(
        "INSERT INTO leads (telefone, nome, ultima_mensagem, status, ctwa_clid) VALUES (?, ?, ?, 'novo', ?)",
        [digits, name || `Lead ${digits.slice(-4)}`, text.slice(0, 500), ctwaClid]
      );
      console.log(`[MySQL] Novo lead ${digits} inserido com sucesso.`);
    }
  } catch (err) {
    console.error('Erro ao salvar lead no MySQL:', err.message);
    if (err instanceof AggregateError) {
      console.error('Detalhes do AggregateError:');
      err.errors.forEach((e, i) => console.error(` Erro ${i+1}:`, e.message));
    } else {
      console.error(err.stack);
    }
  }
}

// Funções para Follow-up
function isBusinessHours() {
  const now = new Date();
  const day = now.getDay(); // 0 = Domingo, 6 = Sábado
  const hour = now.getHours();
  
  // Segunda a Sexta, 09h às 18h
  return day >= 1 && day <= 5 && hour >= 9 && hour < 18;
}

// Helper para pausar execução (sleep)
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// Helper para gerar delay aleatório entre min e max (em milissegundos)
const getRandomDelay = (min, max) => Math.floor(Math.random() * (max - min + 1)) + min;

async function generateAIFollowUp(phoneNumber) {
  try {
    if (!process.env.GEMINI_API_KEY) {
      return "Oi! Notei que você nos chamou mas não finalizamos o atendimento. 😅 Vamos continuar?";
    }

    const history = conversationHistory[phoneNumber] || [];
    const historyText = history.map(msg => `${msg.role === 'user' ? 'Cliente' : 'Você'}: ${msg.content}`).join('\n');

    const systemPrompt = `Você é um atendente de vendas da Tucanet, uma empresa de conectividade e chips para empresas.

HISTÓRICO DA CONVERSA:
${historyText ? historyText : 'Nenhum histórico.'}

INSTRUÇÃO:
Faz 15 minutos que o cliente parou de responder.
Gere uma mensagem curta (1 a 2 frases no máximo) de follow-up adaptada à situação.
Se no histórico recente você enviou um teste (VPN ou Painel), pergunte se deu certo e se conseguiu conectar.
Se você estava explicando algo ou enviou um PIX, pergunte se restou alguma dúvida ou se ele conseguiu finalizar.
Se não, pergunte de forma natural se podemos continuar o atendimento.
Seja amigável, conciso e use emojis.
NÃO use tags como [GERAR_TESTE_VPN]. Retorne APENAS a mensagem para o cliente.`;

    let result;
    for (let attempt = 0; attempt < models.length; attempt++) {
      try {
        const model = getModel();
        result = await model.generateContent(systemPrompt);
        break;
      } catch (err) {
        if (err.message.includes('503') || err.message.includes('429')) {
          currentModelIndex = (currentModelIndex + 1) % models.length;
          if (attempt < models.length - 1) continue;
        }
        throw err;
      }
    }

    let text = result.response.text().trim();
    text = text.replace(/\*\*/g, '*');

    // Add to history
    if (!conversationHistory[phoneNumber]) conversationHistory[phoneNumber] = [];
    conversationHistory[phoneNumber].push({
      role: 'assistant',
      content: text
    });
    saveHistory();

    return text.slice(0, 4096);
  } catch (err) {
    console.error('Erro ao gerar follow-up com IA:', err.message);
    return "Oi! Notei que você nos chamou mas não finalizamos o atendimento. 😅 Vamos continuar?";
  }
}

// Controle de fila global de follow-ups para garantir delay entre TODOS os envios
let followUpQueue = [];
let followUpRunning = false;

async function runFollowUpQueue() {
  if (followUpRunning) return; // Já está processando, não inicia outro ciclo
  followUpRunning = true;

  while (followUpQueue.length > 0) {
    const task = followUpQueue.shift();
    try {
      await task();
    } catch (err) {
      console.error('[Follow-up Queue] Erro ao executar tarefa:', err.message);
    }

    if (followUpQueue.length > 0) {
      const delay = getRandomDelay(30000, 60000);
      console.log(`[Follow-up] Aguardando ${(delay/1000).toFixed(0)}s antes do próximo envio... (${followUpQueue.length} restantes na fila)`);
      await sleep(delay);
    }
  }

  followUpRunning = false;
}

async function processFollowUps() {
  try {
    const now = new Date();
    console.log(`[Follow-up] Iniciando verificação às ${now.toLocaleString()}...`);

    // 1. Follow-up de 15 minutos (Não precisa ser horário comercial, é recuperação imediata)
    const [leads15m] = await pool.query(
      `SELECT l.* FROM leads l 
       LEFT JOIN clientes c ON c.telefone LIKE CONCAT('%', l.telefone, '%')
       WHERE l.follow_up_15m = 0 AND l.status = 'novo' 
       AND l.ultima_interacao <= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
       AND l.ultima_interacao >= DATE_SUB(NOW(), INTERVAL 2 HOUR)
       AND c.id IS NULL`
    );

    for (const lead of leads15m) {
      // Marca imediatamente no banco para evitar reprocessamento em caso de reinício
      await pool.query("UPDATE leads SET follow_up_15m = 1 WHERE id = ?", [lead.id]);
      followUpQueue.push(async () => {
        console.log(`[Follow-up 15m] Enviando para ${lead.telefone}`);
        const msg = await generateAIFollowUp(lead.telefone);
        await sendText(lead.telefone, msg);
      });
    }

    // Follow-ups de longo prazo (Apenas em horário comercial)
    if (isBusinessHours()) {
      // 2. Follow-up de 24 horas
      const [leads24h] = await pool.query(
        `SELECT l.* FROM leads l 
         LEFT JOIN clientes c ON c.telefone LIKE CONCAT('%', l.telefone, '%')
         WHERE l.follow_up_24h = 0 
         AND l.ultima_interacao <= DATE_SUB(NOW(), INTERVAL 24 HOUR)
         AND l.ultima_interacao >= DATE_SUB(NOW(), INTERVAL 48 HOUR)
         AND l.status NOT IN ('convertido', 'perdido')
         AND c.id IS NULL`
      );

      for (const lead of leads24h) {
        await pool.query("UPDATE leads SET follow_up_24h = 1 WHERE id = ?", [lead.id]);
        followUpQueue.push(async () => {
          console.log(`[Follow-up 24h] Enviando para ${lead.telefone}`);
          const msg = `Olá ${lead.nome || ''}! Vi que você nos procurou ontem. Ficou alguma dúvida sobre nossa internet ilimitada ou sobre como ser um revendedor? Estou aqui para ajudar! 😉`;
          await sendText(lead.telefone, msg);
        });
      }

      // 3. Follow-up de 3 dias
      const [leads3d] = await pool.query(
        `SELECT l.* FROM leads l 
         LEFT JOIN clientes c ON c.telefone LIKE CONCAT('%', l.telefone, '%')
         WHERE l.follow_up_3d = 0 
         AND l.ultima_interacao <= DATE_SUB(NOW(), INTERVAL 3 DAY)
         AND l.ultima_interacao >= DATE_SUB(NOW(), INTERVAL 4 DAY)
         AND l.status NOT IN ('convertido', 'perdido')
         AND c.id IS NULL`
      );

      for (const lead of leads3d) {
        await pool.query("UPDATE leads SET follow_up_3d = 1 WHERE id = ?", [lead.id]);
        followUpQueue.push(async () => {
          console.log(`[Follow-up 3d] Enviando para ${lead.telefone}`);
          const msg = "Oi! Notei que ainda não ativamos sua internet ilimitada. Tenho poucas vagas para o servidor de hoje, quer aproveitar para garantir a sua e navegar sem limites? 🚀";
          await sendText(lead.telefone, msg);
        });
      }
    }

    const total = leads15m.length + (isBusinessHours() ? 0 : 0); // já logado acima
    if (followUpQueue.length > 0) {
      console.log(`[Follow-up] ${followUpQueue.length} mensagem(ns) enfileirada(s). Iniciando envio com intervalos de 30-60s...`);
      runFollowUpQueue(); // Inicia sem await — roda em background
    } else {
      console.log('[Follow-up] Nenhum lead pendente encontrado.');
    }

  } catch (err) {
    console.error('Erro ao processar follow-ups:', err.message, err.stack);
  }
}

// Rodar processamento de follow-ups a cada 5 minutos
// DESATIVADO TEMPORARIAMENTE - descomente a linha abaixo para reativar
// setInterval(processFollowUps, 5 * 60 * 1000);

// Modelos em ordem de preferência (fallback automático)
const models = [
  'gemini-3.1-flash-lite',
  'gemini-2.5-flash-lite',
  'gemini-3.5-flash',
  'gemini-2.5-flash'
];

let currentModelIndex = 0;

function getModel() {
  return genAI.getGenerativeModel({ model: models[currentModelIndex] });
}

// Carregar knowledge base
const knowledgeBasePath = path.join(process.cwd(), 'knowledge-base.md');
let knowledgeBase = '';
try {
  knowledgeBase = fs.readFileSync(knowledgeBasePath, 'utf8');
} catch (err) {
  console.warn('Knowledge base não encontrado:', err.message);
}

// Armazenar histórico de conversas por telefone com persistência em arquivo
const historyFilePath = path.join(process.cwd(), 'history.json');
let conversationHistory = {};

try {
  if (fs.existsSync(historyFilePath)) {
    const rawHistory = fs.readFileSync(historyFilePath, 'utf8');
    conversationHistory = JSON.parse(rawHistory);
  }
} catch (err) {
  console.warn('Não foi possível carregar o history.json:', err.message);
}

// Função para salvar histórico
function saveHistory() {
  try {
    fs.writeFileSync(historyFilePath, JSON.stringify(conversationHistory, null, 2));
  } catch (err) {
    console.error('Erro ao salvar history.json:', err.message);
  }
}

// Armazena a expiração da pausa do bot por número (timestamp)
const botPauseUntil = {}; // { '556281068601': timestamp_de_fim_da_pausa }

// Armazenar timers e mensagens pendentes (debounce)
const debounceTimers = {};
const pendingMessages = {};
const processingNumbers = new Set(); // Números que estão com a IA gerando resposta agora
const processedWebhookHashes = new Map(); // hash do body bruto -> timestamp
const processedMessageKeys = new Map(); // message id/fingerprint -> timestamp

// Controle de tempo de testes de VPN e Painel por telefone com persistência em arquivo
const testsFilePath = path.join(process.cwd(), 'tests-history.json');
let vpnTestTimestamps = {}; // { '556281068601': timestamp_do_teste, '556281068601_painel': timestamp_do_teste }

try {
  if (fs.existsSync(testsFilePath)) {
    const rawTests = fs.readFileSync(testsFilePath, 'utf8');
    vpnTestTimestamps = JSON.parse(rawTests);
  }
} catch (err) {
  console.warn('Não foi possível carregar o tests-history.json:', err.message);
}

function saveTestsHistory() {
  try {
    fs.writeFileSync(testsFilePath, JSON.stringify(vpnTestTimestamps, null, 2));
  } catch (err) {
    console.error('Erro ao salvar tests-history.json:', err.message);
  }
}

// API Key do Painel ServEX
const SERVEX_API_KEY = process.env.SERVEX_API_KEY || 'sx_109b1724780283d60011f3584691bca4cc1255d93d360c962edeb9acc569bdad';

// Função para buscar categoria e gerar usuário de teste na API ServEX
async function generateVpnTest() {
  const apiBase = 'https://servex.ws/api';
  const headers = {
    'Authorization': `Bearer ${SERVEX_API_KEY}`,
    'Content-Type': 'application/json'
  };

  try {
    // 1. Obter a primeira categoria disponível
    const catRes = await axios.get(`${apiBase}/categories`, { headers });
    const categories = catRes.data.categories || catRes.data;
    const categoryId = Array.isArray(categories) && categories.length > 0 ? categories[0].id : 1;

    // 2. Gerar dados aleatórios pro usuário (formato tucaXXXX)
    const randomDigits = Math.floor(1000 + Math.random() * 9000); // gera 4 dígitos (ex: 1422)
    const username = `tuca${randomDigits}`;
    const password = username; // mesma senha do usuário

    // 3. Criar o cliente tipo 'test' com 360 minutos (6 horas)
    const payload = {
      username,
      password,
      category_id: categoryId,
      connection_limit: 1,
      duration: 360, // 6 horas em minutos
      type: 'test'
    };

    const createRes = await axios.post(`${apiBase}/clients`, payload, { headers });
    return { success: true, username, password };
  } catch (error) {
    console.error('Erro ao gerar teste no ServEX:', error.response?.data || error.message);
    return { success: false };
  }
}

// Função para gerar um painel de revenda de teste na API ServEX
async function generateResellerTest() {
  const apiBase = 'https://servex.ws/api';
  const headers = {
    'Authorization': `Bearer ${SERVEX_API_KEY}`,
    'Content-Type': 'application/json'
  };

  try {
    // 1. Obter categorias permitidas
    const catRes = await axios.get(`${apiBase}/categories`, { headers });
    const categories = catRes.data.categories || catRes.data;
    const categoryIds = Array.isArray(categories) ? categories.map(c => c.id) : [1];

    // 2. Gerar dados aleatórios pro revendedor (formato tucarevendaxxxx)
    const randomDigits = Math.floor(1000 + Math.random() * 9000);
    const username = `tucarevenda${randomDigits}`;
    const password = username;

    // 3. Criar o revendedor com 2 limites, validade de 1 dia (amanhã)
    const tomorrow = new Date();
    tomorrow.setDate(tomorrow.getDate() + 1);
    const expirationDate = tomorrow.toISOString().split('T')[0]; // YYYY-MM-DD

    const payload = {
      name: `Teste Revenda ${username}`,
      username,
      password,
      max_users: 2, // Limite de 2 usuários
      account_type: 'validity',
      category_ids: categoryIds,
      expiration_date: expirationDate,
      obs: 'Teste automático via Bot'
    };

    await axios.post(`${apiBase}/resellers`, payload, { headers });
    return { success: true, username, password };
  } catch (error) {
    console.error('Erro ao gerar teste de revendedor no ServEX:', error.response?.data || error.message);
    return { success: false };
  }
}

// Função para gerar um PIX no Mercado Pago
async function generatePix(targetPhone, amount) {
  if (isNaN(amount) || amount <= 0) return { success: false, error: 'Valor inválido' };

  let ctwaClid = null;
  try {
    const [leads] = await pool.query("SELECT ctwa_clid FROM leads WHERE telefone = ?", [targetPhone]);
    if (leads.length > 0) ctwaClid = leads[0].ctwa_clid;
  } catch (e) {
    console.error('Erro ao buscar ctwa_clid no MySQL:', e.message);
  }

  try {
    const url = 'https://api.mercadopago.com/v1/payments';
    const data = {
      transaction_amount: Number(amount),
      payment_method_id: 'pix',
      payer: {
        email: 'pagamento@dominio.com',
        first_name: 'Cliente',
        last_name: 'WhatsApp'
      },
      external_reference: `BOTPIX|${targetPhone}|${ctwaClid || 'null'}|${amount.toFixed(2)}`,
      notification_url: MP_NOTIFICATION_URL
    };
    const headers = {
      'Authorization': `Bearer ${process.env.MP_ACCESS_TOKEN}`,
      'X-Idempotency-Key': crypto.randomUUID(),
      'Content-Type': 'application/json'
    };
    const res = await axios.post(url, data, { headers });
    const pixData = res.data;
    console.log(`[PIX] ID: ${pixData.id} | Status: ${pixData.status} | Status detail: ${pixData.status_detail}`);
    const copyPaste = pixData.point_of_interaction?.transaction_data?.qr_code;
    
    if (copyPaste) {
      return { success: true, copyPaste, amount, status: pixData.status, paymentId: pixData.id };
    } else {
      return { success: false, error: 'MP não retornou código PIX' };
    }
  } catch (e) {
    console.error('Erro ao gerar PIX:', e.response?.data || e.message);
    return { success: false, error: e.message };
  }
}

// ID do admin (Sender do webhook, ex: 138951570518038:3@lid)
const ADMIN_SENDER = process.env.ADMIN_SENDER || ''; // ID do admin (ex: 138951570518038:3@lid)

const app = express();
const PORT = process.env.PORT || 3000;
const WUZAPI_BASE_URL = (process.env.WUZAPI_BASE_URL || '').replace(/\/$/, '');
const WUZAPI_ADMIN_TOKEN = process.env.WUZAPI_ADMIN_TOKEN || ''; // Token para receber webhooks
const WUZAPI_SEND_TOKEN = process.env.WUZAPI_SEND_TOKEN || ''; // Token para enviar mensagens
const WEBHOOK_HMAC_KEY = process.env.WEBHOOK_HMAC_KEY || '';
const MP_NOTIFICATION_URL =
  process.env.MP_NOTIFICATION_URL ||
  process.env.SITE_MP_WEBHOOK_URL ||
  'https://tucanet.site/backend/api.php?action=mp.webhook';

// Função para fazer o download de áudio pelo Wuzapi e transcrever usando o Gemini
async function transcribeAudio(audioMsg) {
  try {
    // 1. Fazer o download do áudio via Wuzapi
    // Wuzapi pode retornar campos em CamelCase ou Uppercase dependendo da versão
    const downloadPayload = {
      Url: audioMsg.URL || audioMsg.url,
      Mimetype: audioMsg.mimetype || audioMsg.Mimetype,
      FileSHA256: audioMsg.fileSHA256 || audioMsg.fileSha256,
      FileLength: audioMsg.fileLength || audioMsg.FileLength,
      MediaKey: audioMsg.mediaKey || audioMsg.MediaKey,
      FileEncSHA256: audioMsg.fileEncSHA256 || audioMsg.fileEncSha256,
      DirectPath: audioMsg.directPath || audioMsg.DirectPath
    };
    
    console.log('Baixando áudio do Wuzapi com payload:', JSON.stringify(downloadPayload));
    const downRes = await axios.post(`${WUZAPI_BASE_URL}/chat/downloadaudio`, downloadPayload, {
      headers: {
        'Token': WUZAPI_SEND_TOKEN,
        'Content-Type': 'application/json'
      }
    });
    
    // O Wuzapi pode retornar o base64 direto em downRes.data ou em downRes.data.data
    let base64Audio = '';
    const responseData = downRes.data;
    
    if (typeof responseData === 'string') {
      base64Audio = responseData;
    } else if (responseData && responseData.data) {
      if (typeof responseData.data === 'string') {
        base64Audio = responseData.data;
      } else if (responseData.data.Data && typeof responseData.data.Data === 'string') {
        base64Audio = responseData.data.Data;
      }
    } else if (responseData && responseData.base64 && typeof responseData.base64 === 'string') {
      base64Audio = responseData.base64;
    }
    
    if (!base64Audio) {
      console.error('Resposta do download do áudio:', JSON.stringify(responseData));
      throw new Error('Base64 de áudio não encontrado na resposta');
    }

    // Garantir que é string antes de usar .includes
    base64Audio = String(base64Audio);

    // Limpar prefixo "data:audio/ogg; codecs=opus;base64," ou similar
    if (base64Audio.includes('base64,')) {
      base64Audio = base64Audio.split('base64,')[1];
    }

    // 2. Pedir pro Gemini transcrever
    console.log('Áudio baixado, enviando para o Gemini transcrever...');
    // Para áudio, os novos modelos Flash suportam nativamente
    const model = genAI.getGenerativeModel({ model: 'gemini-3.5-flash' }); 
    
    const result = await model.generateContent([
      {
        inlineData: {
          mimeType: audioMsg.mimetype.split(';')[0] || 'audio/ogg',
          data: base64Audio
        }
      },
      { text: "Transcreva de forma exata e literal o que está sendo dito neste áudio. Retorne APENAS a transcrição sem adicionar comentários." }
    ]);
    
    const transcription = result.response.text().trim();
    console.log(`Transcrição concluída: "${transcription}"`);
    return transcription;
  } catch (error) {
    console.error('Erro na transcrição de áudio:', error.message);
    return null;
  }
}

if (!WUZAPI_BASE_URL || !WUZAPI_ADMIN_TOKEN || !WUZAPI_SEND_TOKEN) {
  console.error('Configure WUZAPI_BASE_URL, WUZAPI_ADMIN_TOKEN e WUZAPI_SEND_TOKEN no arquivo .env');
  process.exit(1);
}

// Captura o corpo bruto para validação HMAC e, em seguida, faz o parse normalmente.
// Limite aumentado para 100mb para suportar imagens/áudios base64 do Wuzapi.
app.use(express.json({
  limit: '100mb',
  verify: (req, _res, buf) => {
    if (req.method === 'POST') {
      req.rawBody = buf.toString('utf8');
    }
  }
}));
app.use(express.urlencoded({
  limit: '100mb',
  extended: true,
  verify: (req, _res, buf) => {
    if (req.method === 'POST') {
      req.rawBody = buf.toString('utf8');
    }
  }
}));

function verifyHmacIfPresent(req) {
  // Se o Wuzapi tiver HMAC configurado, ele enviará x-hmac-signature. Validamos se tivermos a key.
  const signature = req.headers['x-hmac-signature'];
  if (signature && WEBHOOK_HMAC_KEY) {
    const raw = typeof req.rawBody === 'string' ? req.rawBody : '';
    const computed = crypto.createHmac('sha256', WEBHOOK_HMAC_KEY).update(raw, 'utf8').digest('hex');
    try {
      return crypto.timingSafeEqual(Buffer.from(signature), Buffer.from(computed));
    } catch {
      return false;
    }
  }
  // Sem header ou sem key, não bloqueamos.
  return true;
}

function pruneProcessedEntries(store, maxAgeMs) {
  const now = Date.now();
  for (const [key, ts] of store.entries()) {
    if (now - ts > maxAgeMs) {
      store.delete(key);
    }
  }
}

function rememberIfDuplicate(store, key, maxAgeMs) {
  if (!key) return false;
  pruneProcessedEntries(store, maxAgeMs);
  const now = Date.now();
  const seenAt = store.get(key);
  if (seenAt && now - seenAt <= maxAgeMs) {
    return true;
  }
  store.set(key, now);
  return false;
}

function getInboundMessageKey(payload, rawBody, phoneNumber, text) {
  const event = payload?.event || {};
  const info = event.Info || {};
  const msg = event.Message || {};

  const explicitId =
    info.ID ||
    info.Id ||
    info.MessageID ||
    info.MessageId ||
    msg.key?.id ||
    msg.Key?.ID ||
    msg.id ||
    msg.ID ||
    '';

  if (explicitId) {
    return `id:${explicitId}`;
  }

  if (rawBody) {
    const bodyHash = crypto.createHash('sha1').update(String(rawBody)).digest('hex');
    return `body:${bodyHash}`;
  }

  if (phoneNumber && text) {
    return `fallback:${phoneNumber}:${String(text).trim().toLowerCase()}`;
  }

  return '';
}

// Função para limpar campos pesados do log
function redactLargeFields(obj) {
  if (!obj || typeof obj !== 'object') return obj;
  const redacted = Array.isArray(obj) ? [] : {};
  
  for (const key in obj) {
    const val = obj[key];
    if (typeof val === 'string' && val.length > 500) {
      redacted[key] = `[TRUNCATED: ${val.length} chars]`;
    } else if (['thumbnail', 'JPEGThumbnail', 'webMessageInfoBytes'].includes(key)) {
      redacted[key] = '[REDACTED BINARY DATA]';
    } else if (typeof val === 'object' && val !== null) {
      redacted[key] = redactLargeFields(val);
    } else {
      redacted[key] = val;
    }
  }
  return redacted;
}

app.get('/', (_req, res) => {
  res.send('Wuzapi Bot up');
});

app.post('/webhook', async (req, res) => {
  try {
    if (!verifyHmacIfPresent(req)) {
      return res.status(401).send('Invalid signature');
    }

    const contentType = req.headers['content-type'] || '';
    let payload;

    if (contentType.includes('application/x-www-form-urlencoded')) {
      // O Wuzapi pode mandar só JSON no corpo mas com header form-urlencoded
      const { jsonData } = req.body || {};
      if (!jsonData) {
        console.log('Recebeu form-urlencoded mas sem jsonData. Tentando ler como JSON...');
        try {
          payload = JSON.parse(req.rawBody || '{}');
        } catch (e) {
          console.log('Não foi possível ler como JSON. Body recebido:', req.body, 'Raw:', req.rawBody);
          return res.status(400).json({ error: 'Missing jsonData and invalid JSON format' });
        }
      } else {
        payload = JSON.parse(jsonData);
      }
    } else {
      // JSON mode
      payload = req.body || {};
    }

    // --- LOG DEBUG ---
    const rawPreview = (req.rawBody || '').slice(0, 500);
    console.log('\n--- NOVO WEBHOOK RECEBIDO ---');
    console.log('Headers:', redactLargeFields(req.headers));
    console.log('rawBody preview (500 chars):', rawPreview);
    console.log('Payload parsed:', JSON.stringify(redactLargeFields(payload), null, 2));
    console.log('-----------------------------\n');

    // Estrutura esperada: { event: {...}, type: 'Message' | ..., token: '...' }
    const eventType = payload.type || (payload.event && payload.event.Type) || '';
    console.log('eventType:', eventType);

    const rawHash = req.rawBody
      ? crypto.createHash('sha1').update(String(req.rawBody)).digest('hex')
      : '';
    if (rememberIfDuplicate(processedWebhookHashes, rawHash, 2 * 60 * 1000)) {
      console.log('Webhook duplicado ignorado via hash do payload.');
      return res.json({ received: true, duplicate: true });
    }

    if ((eventType || '').toLowerCase() === 'message') {
      // Verifica se é uma reação (ReactionMessage)
      const isReaction = payload.event?.Message?.reactionMessage;
      
      if (isReaction) {
        const reactionText = payload.event.Message.reactionMessage.text;
        const info = payload.event.Info || {};
        const senderID = info.Sender || '';
        
        // A reação vem do nosso próprio número se `IsFromMe` for true no Info
        const isFromAdmin = info.IsFromMe === true || info.FromMe === true || senderID === ADMIN_SENDER;

        // Se fomos nós que reagimos com um robô (🤖), religamos o bot para o chat daquela conversa silenciosamente
        if (isFromAdmin && reactionText === '🤖') {
          // Quando é um @lid, a reação não tem SenderAlt preenchido na maioria das vezes. O ideal é extrair da string de conversa.
          // Vamos varrer tudo que tiver o remoteJID/Chat ou tentar extrair de SenderAlt.
          // O whatsapp as vezes manda o ChatPhone na reação como lid. Vamos iterar sobre todas as chaves possíveis.
          const lidCandidate = info.Chat || info.RemoteJID;
          
          let targetPhone = extractPhoneFrom(info.SenderAlt || info.RecipientAlt || info.ChatPhone || lidCandidate);

          if (targetPhone) {
            botPauseUntil[targetPhone] = 0;
            console.log(`🤖 Bot RELIGADO via reação silenciosa para ${targetPhone}`);
            
            // Opcional: Para ter certeza, já que não sabemos se a pausa foi registrada pelo LID ou pelo telefone real, liberamos ambos.
            if (lidCandidate && lidCandidate.includes('@lid')) {
                const lidDigits = extractPhoneFrom(lidCandidate);
                botPauseUntil[lidDigits] = 0;
                console.log(`🤖 Bot RELIGADO também para LID ${lidDigits}`);
            }
          } else {
            console.warn('Reação recebida, mas não foi possível extrair o telefone alvo:', info);
          }
        }
        
        // Reações não geram resposta de texto, então podemos finalizar aqui
        return res.json({ received: true });
      }

      // Extrair o texto da mensagem (WhatsApp envia em lugares diferentes)
      const msg = (payload.event && payload.event.Message) || {};
      let text = msg.conversation || 
                   (msg.extendedTextMessage && msg.extendedTextMessage.text) || 
                   msg.Body || 
                   msg.Text || '';
                   
      // Verifica se é uma mensagem de ÁUDIO
      const isAudio = msg.audioMessage;
      if (isAudio && (isAudio.url || isAudio.URL)) {
        console.log('Mensagem de áudio detectada, iniciando transcrição...');
        const transcription = await transcribeAudio(isAudio);
        if (transcription) {
          text = `[Áudio transcrito do cliente]: ${transcription}`;
        } else {
          console.warn('Transcrição falhou, ignorando mensagem de áudio');
          return res.json({ received: true });
        }
      }

            console.log('Texto extraído/transcrito:', text);
            console.log('Info:', JSON.stringify((payload.event && payload.event.Info) || {}, null, 2));
            console.log('Message obj:', JSON.stringify(msg, null, 2));

            if (typeof text === 'string' && text.trim().length > 0) {
              const info = (payload.event && payload.event.Info) || {};
              const phoneCandidate =
                info.SenderAlt || info.RecipientAlt || info.ChatPhone || info.SenderPhone || msg.Phone || info.RemoteJID || info.Chat || '';
              
              // Identificador para o Wuzapi (preserva @lid ou @s.whatsapp.net)
              const targetJid = (info.RemoteJID || info.Chat || phoneCandidate || '').toString();
              
              // Identificador numérico para o histórico/controles internos
              const phoneNumber = extractPhoneFrom(phoneCandidate);

              if (!phoneNumber) {
                console.warn('Ignorando resposta: sem telefone utilizável. phoneCandidate=', phoneCandidate);
              } else {
                try {
                  console.log(`Recebeu mensagem de ${phoneNumber}: "${text}"`);

                  const inboundMessageKey = getInboundMessageKey(payload, req.rawBody, phoneNumber, text);
                  if (rememberIfDuplicate(processedMessageKeys, inboundMessageKey, 2 * 60 * 1000)) {
                    console.log(`Mensagem duplicada ignorada para ${phoneNumber}. key=${inboundMessageKey}`);
                    return res.json({ received: true, duplicate: true });
                  }

                  // Capturar ctwa_clid se existir
                  let ctwaClid = msg.messageContextInfo?.ctwa_clid ||
                                 msg.context?.ad?.ctwa ||
                                 msg.ctwa_clid ||
                                 info.ctwa_clid;

                  // Registrar ou atualizar lead no MySQL
                  const pushName = info.PushName || info.pushName || null;
                  await saveOrUpdateLead(phoneNumber, text, pushName, ctwaClid);

                  if (ctwaClid) {
                    console.log(`✅ ctwa_clid encontrado: ${ctwaClid} para ${phoneNumber}`);
                  }

            // Obter o Sender ID do webhook
            const senderID = info.Sender || '';
            console.log(`Sender ID: ${senderID}`);

            // Verifica se a mensagem foi enviada pelo próprio admin
            // Adicionado verificação extra para quando o admin envia via celular e cai como IsFromMe = true
            const isFromAdmin = senderID === ADMIN_SENDER || info.FromMe === true || info.IsFromMe === true || msg.key?.fromMe === true;

            // Prevenção extra: Se o alvo para o qual estamos respondendo for nós mesmos, ignora
            if (phoneNumber === ADMIN_SENDER || phoneNumber === ADMIN_SENDER.split('@')[0] || phoneNumber === extractPhoneFrom(ADMIN_SENDER)) {
              console.log('Ignorando mensagem: O alvo (phoneNumber) é o próprio admin');
              return res.json({ received: true });
            }

            if (isFromAdmin) {
              // Se for o admin, verificamos se é um comando
              const adminResponse = await handleAdminCommand(text, senderID, phoneNumber);
              if (adminResponse) {
                console.log('Comando admin processado');
                if (adminResponse.pixCopyPaste) {
                  await sendText(targetJid, adminResponse.text);
                  await sleep(1500);
                  await sendText(targetJid, adminResponse.pixCopyPaste);
                } else {
                  await sendText(targetJid, adminResponse);
                }
              } else {
                // Se não for um comando, é uma intervenção humana normal do admin no chat.
                // Pausamos o robô por 24 horas para este número.
                const HORA_EM_MS = 24 * 60 * 60 * 1000;
                botPauseUntil[phoneNumber] = Date.now() + HORA_EM_MS;
                console.log(`Intervenção humana (Admin) detectada. Bot PAUSADO para ${phoneNumber} por 24h.`);
              }
            } else {
              // É uma mensagem do cliente (não do admin)
              const isPaused = botPauseUntil[phoneNumber] && botPauseUntil[phoneNumber] > Date.now();
              
              if (isPaused) {
                console.log(`Bot está pausado para ${phoneNumber}, ignorando mensagem do cliente.`);
              } else {
                // Bot está ligado e não é comando, agrupar mensagens e processar com IA
                if (!pendingMessages[phoneNumber]) {
                  pendingMessages[phoneNumber] = [];
                }
                pendingMessages[phoneNumber].push(text);

                // Se já estiver processando esse número, o loop do 'while' já ativo cuidará das novas mensagens no buffer.
                // Não criamos um novo timer para não sobrepor respostas.
                if (processingNumbers.has(phoneNumber)) {
                  console.log(`[Debounce] ${phoneNumber} já está em processamento. Mensagem adicionada ao buffer.`);
                  return res.json({ received: true, queued: true });
                }

                if (debounceTimers[phoneNumber]) {
                  clearTimeout(debounceTimers[phoneNumber]);
                }

                // Aguarda 12 segundos de inatividade antes de iniciar o processamento
                debounceTimers[phoneNumber] = setTimeout(async () => {
                  delete debounceTimers[phoneNumber];
                  
                  if (processingNumbers.has(phoneNumber)) return;
                  processingNumbers.add(phoneNumber);

                  try {
                    // Loop para processar todas as mensagens que chegarem enquanto o bot pensa/digita
                    while (pendingMessages[phoneNumber] && pendingMessages[phoneNumber].length > 0) {
                      
                      // Pequena espera extra para garantir que o cliente terminou de mandar mensagens "picadas"
                      await new Promise(r => setTimeout(r, 1500));

                      const combinedText = pendingMessages[phoneNumber].join('\n');
                      pendingMessages[phoneNumber] = []; // Limpa o buffer para o próximo ciclo

                      console.log(`Gerando resposta com IA para ${phoneNumber}: "${combinedText}"`);
                      const aiResponse = await generateAIResponse(combinedText, phoneNumber, targetJid);
                      
                      if (aiResponse && aiResponse.text) {
                        await sendText(targetJid, aiResponse.text);
                        // Se tem PIX, envia o código copia e cola como mensagem separada
                        if (aiResponse.pixCopyPaste) {
                          await sleep(1500);
                          await sendText(targetJid, aiResponse.pixCopyPaste);
                        }
                        if (aiResponse.sendVideo) {
                           const videosDir = path.resolve(__dirname, '../videos');
                           console.log(`[Vídeo] process.cwd()=${process.cwd()} | videosDir=${videosDir}`);
                           const videos = [
                             { file: 'rotear.mp4', caption: '🛜 Como rotear para celulares☝️' },
                             { file: 'tucanetandroidvideo.mp4', caption: '📲 Como usar o app ☝️' }
                           ];
                           for (const video of videos) {
                             const videoPath = path.join(videosDir, video.file);
                             const exists = fs.existsSync(videoPath);
                             console.log(`[Vídeo] ${videoPath} | existe=${exists}`);
                             if (exists) {
                               const stats = fs.statSync(videoPath);
                               console.log(`[Vídeo] Tamanho: ${(stats.size / 1024 / 1024).toFixed(2)}MB`);
                               const result = await sendVideo(targetJid, videoPath, video.caption);
                               console.log(`[Vídeo] Resposta da API:`, JSON.stringify(result));
                               await sleep(3000);
                             } else {
                               console.error(`[Vídeo] ARQUIVO NÃO ENCONTRADO: ${videoPath}`);
                             }
                           }
                        }
                      }

                      // Se o cliente mandou algo novo enquanto o bot gerava/enviava a resposta anterior,
                      // damos um fôlego antes de processar o restante do buffer
                      if (pendingMessages[phoneNumber] && pendingMessages[phoneNumber].length > 0) {
                        console.log(`[Fila] ${phoneNumber} enviou novas mensagens durante o processamento. Continuando loop...`);
                        await new Promise(r => setTimeout(r, 3000));
                      }
                    }
                  } catch (err) {
                    console.error(`Erro no loop de processamento para ${phoneNumber}:`, err.message);
                  } finally {
                    processingNumbers.delete(phoneNumber);
                    // Não deletamos o array pendingMessages para não quebrar pushes simultâneos, 
                    // apenas garantimos que ele comece limpo no próximo evento se o while terminou.
                  }
                }, 12000);
              }
            }
          } catch (e) {
            const status = e?.response?.status;
            const data = e?.response?.data;
            const details = data || e?.message || e;
            console.error('Falha ao enviar resposta:', { status, details });
          }
        }
      } else {
        console.log('Mensagem vazia ignorada');
      }
    } else {
      console.log('Evento ignorado, tipo não é Message:', eventType);
    }

    // Responda rápido 200 OK
    res.json({ received: true });
  } catch (err) {
    console.error('Webhook error:', err);
    res.status(500).json({ error: 'internal_error' });
  }
});

function extractPhoneFrom(value) {
  if (!value) return '';
  // valores possíveis: "5491155554444" ou "5491155554444@s.whatsapp.net" ou "556281068601:7@s.whatsapp.net"
  const s = String(value);
  
  // Primeiro, remover tudo depois do @ (remove @s.whatsapp.net, @lid, etc)
  const beforeAt = s.split('@')[0];
  
  // Depois, remover tudo depois do : (remove :7, :1, etc)
  const beforeColon = beforeAt.split(':')[0];
  
  // Extrair apenas números
  const digits = beforeColon.replace(/[^0-9]/g, '');
  
  console.log(`[extractPhoneFrom] input="${value}" -> beforeAt="${beforeAt}" -> beforeColon="${beforeColon}" -> digits="${digits}"`);
  
  return digits || '';
}

async function sendText(phone, body) {
  const url = `${WUZAPI_BASE_URL}/chat/send/text`;
  const presenceUrl = `${WUZAPI_BASE_URL}/chat/presence`;
  const headers = { 'Token': WUZAPI_SEND_TOKEN, 'Content-Type': 'application/json' };
  
  // Se vier apenas números, adiciona o sufixo padrão. Se já tiver @lid ou @s.whatsapp.net, mantém.
  const target = String(phone).includes('@') ? phone : `${phone}@s.whatsapp.net`;
  const data = { Phone: target, Body: body };

  try {
    // 1. Ativar "digitando..."
    // Note: Conforme APIWuzapi.md, o campo Media deve estar presente (vazio para texto)
    // Usamos o target (JID completo) pois já vimos que o status aparece no topo.
    await axios.post(presenceUrl, { Phone: target, State: 'composing', Media: '' }, { headers }).catch(() => {});
    
    // 2. Pequeno delay baseado no tamanho do texto para parecer humano (mínimo 1.5s, máximo 4s)
    const typingTime = Math.min(Math.max(body.length * 50, 1500), 4000);
    await new Promise(r => setTimeout(r, typingTime));

    // 3. Enviar a mensagem
    const resp = await axios.post(url, data, { headers, timeout: 15000 });

    // 4. Parar "digitando..."
    await axios.post(presenceUrl, { Phone: target, State: 'paused', Media: '' }, { headers }).catch(() => {});

    return resp.data;
  } catch (error) {
    console.error('Erro ao enviar texto com presence:', error.message);
    // Fallback: tenta enviar sem presence se falhar
    const resp = await axios.post(url, data, { headers, timeout: 15000 }).catch(() => ({ data: null }));
    return resp ? resp.data : null;
  }
}

async function sendVideo(phone, filePath, caption = '') {
  try {
    const videoData = fs.readFileSync(filePath);
    const base64Video = videoData.toString('base64');
    const embeddedVideo = `data:video/mp4;base64,${base64Video}`;

    const url = `${WUZAPI_BASE_URL}/chat/send/video`;
    const target = String(phone).includes('@') ? phone : `${phone}@s.whatsapp.net`;
    const data = { Phone: target, Video: embeddedVideo, Caption: caption };

    const headers = { 'Token': WUZAPI_SEND_TOKEN, 'Content-Type': 'application/json' };
    
    console.log(`Enviando vídeo para ${target} (${filePath})...`);
    // Upload base64 video could take longer so timeout needs to be higher
    const resp = await axios.post(url, data, { 
      headers, 
      timeout: 60000, 
      maxContentLength: Infinity, 
      maxBodyLength: Infinity 
    });
    console.log(`Vídeo enviado com sucesso para ${target}.`);
    return resp.data;
  } catch (error) {
    console.error('Erro ao enviar vídeo:', error.response?.data || error.message);
    return null;
  }
}

async function handleAdminCommand(message, senderID, targetPhone) {
  const cmd = message.trim().toLowerCase();
  
  // Verificar se é comando (começa com /)
  if (!cmd.startsWith('/')) {
    return null; // Não é comando
  }

  // Verificar se é admin (comparar Sender ID)
  if (senderID !== ADMIN_SENDER) {
    console.warn(`Tentativa de comando de sender não autorizado: ${senderID} (esperado: ${ADMIN_SENDER})`);
    return null; // Não é admin, não processa comando
  }

  // Comando para gerar PIX: /pix 30 ou /pix30
  let amount = 0;
  if (cmd.startsWith('/pix ')) {
    amount = parseFloat(cmd.split(' ')[1].replace(',', '.'));
  } else if (cmd.startsWith('/pix') && cmd.length > 4 && !isNaN(cmd.substring(4).replace(',', '.'))) {
    amount = parseFloat(cmd.substring(4).replace(',', '.'));
  }

  if (amount > 0) {
    const pix = await generatePix(targetPhone, amount);
    if (pix.success) {
      return { text: `✅ PIX gerado! Valor: *R$ ${amount.toFixed(2).replace('.', ',')}*\n\n👇 Código copia e cola na próxima mensagem:`, pixCopyPaste: pix.copyPaste };
    } else {
      return `❌ Falha ao gerar PIX: ${pix.error}`;
    }
  }

  if (cmd === '/ligarbot') {
    // Para religar manualmente o bot, zera a pausa
    botPauseUntil[targetPhone] = 0;
    console.log(`Bot LIGADO manualmente para ${targetPhone} pelo admin:`, senderID);
    return `✅ Bot religado e voltará a responder ${targetPhone}!`;
  }

  if (cmd === '/desligarbot') {
    // Pausa por um tempo muito longo (ex: 10 anos) caso queira desligar manual permanentemente
    botPauseUntil[targetPhone] = Date.now() + (10 * 365 * 24 * 60 * 60 * 1000);
    console.log(`Bot DESLIGADO manualmente para ${targetPhone} pelo admin:`, senderID);
    return `✅ Bot desligado permanentemente para ${targetPhone}! (Use /ligarbot para voltar)`;
  }

  if (cmd === '/status') {
    const isPaused = botPauseUntil[targetPhone] && botPauseUntil[targetPhone] > Date.now();
    let status = isPaused ? '� DESLIGADO (Em Pausa)' : '� LIGADO';
    if (isPaused) {
      const restamHoras = Math.round((botPauseUntil[targetPhone] - Date.now()) / (60 * 60 * 1000));
      status += ` (Volta em aprox. ${restamHoras}h)`;
    }
    return `Status do bot para ${targetPhone}: ${status}`;
  }

  return null; // Não é comando admin reconhecido
}

async function generateAIResponse(userMessage, phoneNumber, targetJid) {
  try {
    if (!process.env.GEMINI_API_KEY) {
      console.warn('GEMINI_API_KEY não configurada, retornando resposta padrão');
      return { text: 'Olá! Como posso ajudar?', sendVideo: false };
    }

    // Inicializar histórico do cliente se não existir
    if (!conversationHistory[phoneNumber]) {
      conversationHistory[phoneNumber] = [];
    }

    // Adicionar mensagem do usuário ao histórico
    conversationHistory[phoneNumber].push({
      role: 'user',
      content: userMessage
    });

    // Aumentamos para 50 mensagens para garantir excelente retenção de memória de longo prazo (salvo em disco)
    if (conversationHistory[phoneNumber].length > 50) {
      conversationHistory[phoneNumber] = conversationHistory[phoneNumber].slice(-50);
    }
    
    // Salva histórico no JSON após adição do cliente
    saveHistory();

    // Construir prompt com knowledge base e histórico
    const systemPrompt = `Você é o Marcos, um atendente de vendas da Tucanet, uma empresa de conectividade e chips para empresas.

INSTRUÇÕES E CONHECIMENTO:
${knowledgeBase}

HISTÓRICO DA CONVERSA:
${conversationHistory[phoneNumber].map(msg => `${msg.role === 'user' ? 'Cliente' : 'Você'}: ${msg.content}`).join('\n')}

INFORMAÇÕES DE CONTEXTO:
Horário atual: ${new Date().toLocaleString('pt-BR', { timeZone: 'America/Sao_Paulo' })}

Responda a próxima mensagem do cliente de forma natural, amigável e profissional. Baseie-se nas informações acima.

REGRAS CRÍTICAS - NUNCA QUEBRE ESTAS REGRAS:
- NUNCA gere ou invente um código PIX, QR code, código EMV ou qualquer sequência numérica de pagamento. Isso inclui qualquer texto começando com "00020126" ou similar.
- Quando o cliente quiser pagar, use EXCLUSIVAMENTE a tag [GERAR_PIX_VALOR] substituindo VALOR pelo número. Exemplos: [GERAR_PIX_30] ou [GERAR_PIX_49.90].
- O sistema irá gerar o PIX real automaticamente a partir dessa tag. Você NÃO precisa gerar o código.`;

    let result;
    let lastError;

    // Tentar com fallback automático de modelos
    for (let attempt = 0; attempt < models.length; attempt++) {
      try {
        const model = getModel();
        console.log(`Tentando com modelo: ${models[currentModelIndex]}`);
        result = await model.generateContent(systemPrompt);
        break; // Sucesso, sair do loop
      } catch (err) {
        lastError = err;
        console.warn(`Modelo ${models[currentModelIndex]} falhou:`, err.message);
        
        // Se for erro 503 (sobrecarregado) ou 429 (rate limit), tentar próximo modelo
        if (err.message.includes('503') || err.message.includes('429')) {
          currentModelIndex = (currentModelIndex + 1) % models.length;
          console.log(`Mudando para modelo: ${models[currentModelIndex]}`);
          if (attempt < models.length - 1) continue;
        }
        
        throw err; // Se não for 503/429, lançar erro
      }
    }

    const response = result.response;
    let text = response.text();
    let sendVideoFlag = false;

    // Interceptar requisição de teste de VPN
    if (text.includes('[GERAR_TESTE_VPN]')) {
      const DOIS_DIAS_EM_MS = 48 * 60 * 60 * 1000; // 48 horas
      const lastTest = vpnTestTimestamps[phoneNumber] || 0;
      
      if (Date.now() - lastTest < DOIS_DIAS_EM_MS) {
        // Bloqueia e avisa que o limite foi atingido
        text = text.replace(/\[GERAR_TESTE_VPN\]/g, '\n\n⚠️ Percebi que você já gerou um teste nas últimas 48 horas. Para manter a qualidade da rede, cada usuário pode solicitar apenas um teste a cada 2 dias. Se você curtiu o serviço, me chame para escolhermos seu plano oficial! 😉');
      } else {
        // Tenta gerar na API
        const testData = await generateVpnTest();
        if (testData.success) {
          vpnTestTimestamps[phoneNumber] = Date.now();
          saveTestsHistory(); // Salva em arquivo
          const testeMsg = `\n\n✅ *SEU TESTE ESTÁ PRONTO (DURAÇÃO: 6 HORAS)*\n\n*Usuário:* \`${testData.username}\`\n*Senha:* \`${testData.password}\`\n\n📲 *Como Configurar e Conectar (Passo a Passo)*\n\n1️⃣ *BAIXE O APP:* https://play.google.com/store/apps/details?id=app.aranhax\n\n2️⃣ *Abra o app* (conectado a alguma internet para ele atualizar) e selecione a configuração correspondente à sua operadora.\n\n3️⃣ *Digite o usuário e senha* acima.\n\n4️⃣ *Tente conectar.*\n➡️ Se não conectar, teste a próxima opção de configuração da mesma operadora dentro do app.\n\n5️⃣ Se aparecer *ERRO DE USUÁRIO/SENHA*, me envie uma mensagem para verificar.\n\n6️⃣ Se nenhuma opção conectar, verifique se os dados móveis estão ligados no chip correto e tente novamente! 🚀`;
          text = text.replace(/\[GERAR_TESTE_VPN\]/g, testeMsg);
          sendVideoFlag = true;
        } else {
           text = text.replace(/\[GERAR_TESTE_VPN\]/g, '\n\n❌ Poxa, nosso servidor de testes está gerando uma instabilidade momentânea e não consegui criar seu acesso agora. Você pode tentar me pedir novamente daqui a pouco?');
        }
      }
    }

    // Interceptar requisição de teste de PAINEL (Revenda)
    if (text.includes('[GERAR_TESTE_PAINEL]')) {
      const TRES_DIAS_EM_MS = 72 * 60 * 60 * 1000; // 72 horas
      // Usamos a mesma estrutura de timestamps, mas com chave diferente pra não conflitar
      const painelKey = `${phoneNumber}_painel`;
      const lastTest = vpnTestTimestamps[painelKey] || 0;
      
      if (Date.now() - lastTest < TRES_DIAS_EM_MS) {
        text = text.replace(/\[GERAR_TESTE_PAINEL\]/g, '\n\n⚠️ Percebi que você já gerou um painel de teste nas últimas 72 horas. Me chame para escolhermos um plano de revenda e começarmos a faturar! 🚀');
      } else {
        const testData = await generateResellerTest();
        if (testData.success) {
          vpnTestTimestamps[painelKey] = Date.now();
          saveTestsHistory(); // Salva em arquivo
          const testeMsg = `\n\n✅ *SEU PAINEL DE TESTE ESTÁ PRONTO (DURAÇÃO: 1 DIA)*\n\n*Acesse o painel:* https://servex.ws/\n*Usuário:* \`${testData.username}\`\n*Senha:* \`${testData.password}\`\n\nVocê tem **2 limites** para criar testes para seus clientes hoje. Acesse o painel, crie um usuário e veja como é fácil! 😉\n\n📲 *Como seu cliente deve conectar (Passo a Passo)*\n\n1️⃣ *BAIXE O APP:* https://play.google.com/store/apps/details?id=app.aranhax\n\n2️⃣ *Abra o app* (conectado a alguma internet para ele atualizar) e selecione a configuração correspondente à operadora.\n\n3️⃣ *Digite o usuário e senha* que você criar no painel.\n\n4️⃣ *Tente conectar.*\n➡️ Se não conectar, teste a próxima opção de configuração da mesma operadora dentro do app.`;
          text = text.replace(/\[GERAR_TESTE_PAINEL\]/g, testeMsg);
          sendVideoFlag = true;
        } else {
           text = text.replace(/\[GERAR_TESTE_PAINEL\]/g, '\n\n❌ Poxa, nosso sistema de criação de painéis está com uma lentidão. Você pode tentar me pedir novamente daqui a pouco?');
        }
      }
    }

    // Interceptar requisição de PIX pelo BOT
    let pixCopyPaste = null;
    let pixAmount = null;
    const pixMatch = text.match(/\[GERAR_PIX_(\d+(?:[\.,]\d+)?)\]/);
    if (pixMatch) {
      const amount = parseFloat(pixMatch[1].replace(',', '.'));
      if (amount > 0) {
        const pixData = await generatePix(phoneNumber, amount);
        if (pixData.success) {
          pixCopyPaste = pixData.copyPaste;
          pixAmount = amount;
          const pixMsg = `\n\n✅ *PIX GERADO!* Valor: *R$ ${amount.toFixed(2).replace('.', ',')}*\n\n👇 O código copia e cola será enviado na próxima mensagem.\n\nApós o pagamento, seu acesso será liberado automaticamente! 😉`;
          text = text.replace(/\[GERAR_PIX_.*?\]/g, pixMsg);
        } else {
          text = text.replace(/\[GERAR_PIX_.*?\]/g, '\n\n❌ Tive um problema técnico ao gerar seu PIX. Poderia tentar novamente em alguns instantes?');
        }
      }
    }

    // Corrigir formatação: converter ** para * (negrito duplo para simples)
    text = text.replace(/\*\*/g, '*');

    // Adicionar resposta ao histórico
    conversationHistory[phoneNumber].push({
      role: 'assistant',
      content: text
    });
    
    // Salva histórico no JSON após resposta do bot
    saveHistory();

    return { text: text.slice(0, 4096), sendVideo: sendVideoFlag, pixCopyPaste, pixAmount }; // Limita a 4096 chars (limite do WhatsApp)
  } catch (err) {
    console.error('Erro ao chamar Gemini após tentar todos os modelos:', err.message);
    return { text: 'Poxa, minha internet deu uma oscilada aqui e não carregou direito sua mensagem. Pode repetir, por favor?', sendVideo: false };
  }
}

async function sendMetaConversion(ctwaClid, value) {
  const pixelId = process.env.META_PIXEL_ID;
  const token = process.env.META_ACCESS_TOKEN;
  if (!pixelId || !token) return;
  
  try {
    const url = `https://graph.facebook.com/v19.0/${pixelId}/events`;
    const data = {
      data: [
        {
          event_name: 'Purchase',
          event_time: Math.floor(Date.now() / 1000),
          action_source: 'business_messaging',
          user_data: { ctwa_clid: ctwaClid },
          custom_data: { currency: 'BRL', value: Number(value) }
        }
      ]
    };
    
    await axios.post(url, data, {
      headers: {
        'Authorization': `Bearer ${token}`,
        'Content-Type': 'application/json'
      }
    });
    console.log(`Evento de conversão (Purchase) enviado para Meta (ctwa_clid: ${ctwaClid}, valor: ${value})`);
  } catch (error) {
    console.error('Erro ao enviar evento CAPI para Meta:', error.response?.data || error.message);
  }
}

app.post('/webhook/mpago', async (req, res) => {
  res.sendStatus(200);
  try {
    const paymentId = req.query?.['data.id'] || req.query?.id || req.body?.data?.id || req.body?.id;
    const type = req.query?.type || req.body?.type || req.body?.action;
    
    if (type === 'payment' && paymentId) {
      console.log(`Verificando pagamento MP: ${paymentId}`);
      const url = `https://api.mercadopago.com/v1/payments/${paymentId}`;
      const headers = { 'Authorization': `Bearer ${process.env.MP_ACCESS_TOKEN}` };
      const response = await axios.get(url, { headers });
      const payment = response.data;
      
      if (payment.status === 'approved') {
        const ref = payment.external_reference;
        if (ref) {
          const [phone, ctwaClid] = ref.split('|');
          if (ctwaClid && ctwaClid !== 'null') {
             console.log(`Pagamento aprovado para o ctwa_clid: ${ctwaClid}, enviando evento CAPI...`);
             await sendMetaConversion(ctwaClid, payment.transaction_amount);
             if (phone) {
                await sendText(phone, "Seu pagamento foi confirmado! Muito obrigado.");
             }
          }
        }
      }
    }
  } catch (error) {
    console.error('Erro no webhook MP:', error.message);
  }
});

app.listen(PORT, () => {
  console.log(`Wuzapi Bot listening on port ${PORT}`);
});