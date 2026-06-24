import axios from 'axios';
import dotenv from 'dotenv';
import fs from 'fs';
import path from 'path';

dotenv.config();

// Configurações do .env
const WUZAPI_BASE_URL = (process.env.WUZAPI_BASE_URL || '').replace(/\/$/, '');
const WUZAPI_TOKENS = (process.env.WUZAPI_TOKENS || '').split(',').map(t => t.trim()).filter(t => t);
const START_HOUR = parseInt(process.env.START_HOUR || '8');
const END_HOUR = parseInt(process.env.END_HOUR || '21');
const DAILY_LIMIT = parseInt(process.env.DAILY_LIMIT || '35');
const MESSAGE_TEMPLATE_FILE = process.env.MESSAGE_TEMPLATE_FILE || 'mensagem.txt';
const IMAGE_PATH = process.env.IMAGE_PATH || 'propagandaiptv.png';
const NUMBERS_CSV = process.env.NUMBERS_CSV || 'numeros.csv';
const RANDOM_DELAY_VARIATION = parseInt(process.env.RANDOM_DELAY_VARIATION || '30');

const STATUS_FILE = path.join(process.cwd(), 'sender_status.json');

// Estado do bot
let senderStatus = {
    sentCount: {}, // { token: count_today }
    lastSentDay: new Date().toDateString(),
    sentNumbersToday: [] // Números que já receberam hoje
};

// Carregar status persistente
function loadStatus() {
    if (fs.existsSync(STATUS_FILE)) {
        try {
            const data = JSON.parse(fs.readFileSync(STATUS_FILE, 'utf8'));
            senderStatus = { ...senderStatus, ...data };
            
            if (senderStatus.lastSentDay !== new Date().toDateString()) {
                console.log('🌅 Novo dia detectado. Resetando contadores.');
                senderStatus.sentCount = {};
                senderStatus.sentNumbersToday = [];
                senderStatus.lastSentDay = new Date().toDateString();
                saveStatus();
            }
        } catch (e) {
            console.error('Erro ao carregar status:', e.message);
        }
    }
}

function saveStatus() {
    fs.writeFileSync(STATUS_FILE, JSON.stringify(senderStatus, null, 2));
}

// Carregar números do CSV
function getTargetNumbers() {
    if (!fs.existsSync(NUMBERS_CSV)) return [];
    const content = fs.readFileSync(NUMBERS_CSV, 'utf8');
    return content.split('\n')
        .map(line => line.trim())
        .filter(line => line && !line.startsWith('phone_number') && !line.startsWith('#'))
        .map(line => line.split(',')[0].replace(/\D/g, ''))
        .filter(num => num.length >= 10);
}

// Preparar imagem em base64
function getImageData() {
    if (!fs.existsSync(IMAGE_PATH)) return null;
    const bitmap = fs.readFileSync(IMAGE_PATH);
    const base64 = Buffer.from(bitmap).toString('base64');
    const ext = path.extname(IMAGE_PATH).replace('.', '').toLowerCase();
    const mime = ext === 'png' ? 'image/png' : 'image/jpeg';
    return `data:${mime};base64,${base64}`;
}

async function sendImage(token, phone, caption, imageData) {
    try {
        const url = `${WUZAPI_BASE_URL}/chat/send/image`;
        const headers = { 'Token': token, 'Content-Type': 'application/json' };
        
        // Ativar presença com pequeno delay aleatório entre tokens para não baterem no mesmo ms
        await new Promise(r => setTimeout(r, Math.random() * 2000));
        await axios.post(`${WUZAPI_BASE_URL}/chat/presence`, { Phone: phone, State: 'composing', Media: 'image' }, { headers }).catch(() => {});
        
        const data = { Phone: phone, Caption: caption, Image: imageData };
        const resp = await axios.post(url, data, { headers, timeout: 60000 });
        
        // Registrar sucesso
        senderStatus.sentCount[token] = (senderStatus.sentCount[token] || 0) + 1;
        senderStatus.sentNumbersToday.push(phone);
        saveStatus();
        
        await axios.post(`${WUZAPI_BASE_URL}/chat/presence`, { Phone: phone, State: 'paused', Media: 'image' }, { headers }).catch(() => {});

        return true;
    } catch (error) {
        console.error(`❌ Erro ao enviar para ${phone} via Token ${token.slice(0,5)}:`, error.response?.data || error.message);
        return false;
    }
}

// Funções auxiliares de horário
function isWithinWorkingHours(hour, start, end) {
    if (start === end) return true; // Se forem iguais, assume 24h
    if (start < end) {
        return hour >= start && hour < end;
    } else {
        // Horário que atravessa a meia-noite (ex: 22h às 06h)
        return hour >= start || hour < end;
    }
}

function getWorkingSeconds(start, end) {
    let hours;
    if (start < end) {
        hours = end - start;
    } else if (start > end) {
        hours = (24 - start) + end;
    } else {
        hours = 24;
    }
    return hours * 3600;
}

async function runWave() {
    loadStatus();
    const now = new Date();
    const hour = now.getHours();

    if (!isWithinWorkingHours(hour, START_HOUR, END_HOUR)) {
        console.log(`[${now.toLocaleTimeString()}] Fora do horário de funcionamento (${START_HOUR}h - ${END_HOUR}h).`);
        return;
    }

    const allNumbers = getTargetNumbers();
    const pendingNumbers = allNumbers.filter(num => !senderStatus.sentNumbersToday.includes(num));

    if (pendingNumbers.length === 0) {
        console.log(`[${now.toLocaleTimeString()}] Todos os números da lista já receberam hoje.`);
        return;
    }

    const caption = fs.readFileSync(MESSAGE_TEMPLATE_FILE, 'utf8');
    const imageData = getImageData();

    if (!imageData) {
        console.error('❌ Erro: Arquivo de imagem não encontrado!');
        return;
    }

    // Identificar tokens que ainda têm saldo
    const availableTokens = WUZAPI_TOKENS.filter(token => (senderStatus.sentCount[token] || 0) < DAILY_LIMIT);

    if (availableTokens.length === 0) {
        console.log('🛑 Todos os tokens atingiram o limite diário.');
        return;
    }

    // Pegar um grupo de números (um para cada token disponível)
    const numbersToProcess = pendingNumbers.slice(0, availableTokens.length);

    console.log(`[${now.toLocaleTimeString()}] Iniciando WAVE: enviando ${numbersToProcess.length} mensagens simultâneas...`);

    // Disparar em paralelo
    const promises = numbersToProcess.map((phone, index) => {
        const token = availableTokens[index];
        return sendImage(token, phone, caption, imageData);
    });

    await Promise.all(promises);
    console.log(`[${now.toLocaleTimeString()}] WAVE finalizada.`);
}

function startLoop() {
    const totalWavesPerDay = DAILY_LIMIT; // Faremos uma wave para cada 1 crédito de saldo
    const workingSeconds = getWorkingSeconds(START_HOUR, END_HOUR);
    const intervalMs = (workingSeconds / totalWavesPerDay) * 1000;
    
    console.log(`🚀 Multi-Sender IPTV Iniciado (Modo WAVE).`);
    const scheduleStr = START_HOUR === END_HOUR ? "24h (Ininterrupto)" : `${START_HOUR}h às ${END_HOUR}h`;
    console.log(`⏰ Horário: ${scheduleStr}`);
    console.log(`📊 Capacidade: ${WUZAPI_TOKENS.length} tokens x ${DAILY_LIMIT} msg = ${WUZAPI_TOKENS.length * DAILY_LIMIT} envios/dia.`);
    console.log(`⏱️ Intervalo entre waves: ~${Math.round(intervalMs / 60000)} minutos.`);

    async function loop() {
        await runWave();
        const variationMs = (Math.random() - 0.5) * RANDOM_DELAY_VARIATION * 1000;
        const nextWait = intervalMs + variationMs;
        setTimeout(loop, nextWait);
    }

    loop();
}

if (WUZAPI_TOKENS.length > 0) {
    startLoop();
} else {
    console.error('❌ Nenhum WUZAPI_TOKEN encontrado no .env');
}
