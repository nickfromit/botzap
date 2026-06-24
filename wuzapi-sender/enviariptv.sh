#!/bin/bash
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"

# Ir para o diretório do script
cd "$(dirname "$0")"

# Criar diretório de logs se não existir
mkdir -p logs

# Configurações
TOKEN="7774"
API_URL="http://localhost:8080/chat/send/image"
TEXT_URL="http://localhost:8080/chat/send/text"
PRESENCE_URL="http://localhost:8080/chat/presence"
ARQUIVO_CSV="numeros.csv"
INTERVALO_DIGITACAO=3
IMAGEM_PATH="propagandaiptv.png"
LEGENDA=" *IPTV PREMIUM - O MELHOR DO ENTRETENIMENTO!* 

Transforme sua TV em um cinema em casa com o serviço de IPTV mais completo do mercado!

🎬 *FILMES E SÉRIES*
🎥 Todos os lançamentos do cinema
� Séries completas das melhores produtoras
🎭 Documentários exclusivos
🌟 Conteúdo para toda a família

⚽ *ESPORTES AO VIVO*
⚽ Todos os jogos do Brasileirão
🏆 Copa Libertadores e Sul-Americana
🏀 NBA e melhores campeonatos internacionais
🥊 UFC e eventos de MMA

📺 *CANAIS PREMIUM*
📰 Notícias 24h
👶 Canais infantis educativos
🎵 Música e clipes variados
🌍 Canais internacionais

💻 *COMPATIBILIDADE TOTAL*
📱 Smart TV e Android TV
🖥️ Computadores (Windows/Mac/Linux)
📲 Celulares (Android/iOS)
📺 TV Box e dispositivos similares

💰 *PROMOÇÃO ESPECIAL*
Apenas R$ 29,90/mês
Sem fidelidade!
Teste grátis por 12 horas!

📍 Assine agora pelo link abaixo:
👉 https://wa.me/5562981068601
📸 Instagram: @link5gtelecom

IPTV Premium - Seu entretenimento garantido!
"

# Mensagem de rodapé (segunda mensagem)
MSG_RODAPE="_Se não quiser mais receber nossas mensagens, digite SAIR_"

# Contador de envios bem‑sucedidos (para controle da pausa)
SUCESSOS=0
PAUSA_MIN=1800
PAUSA_MAX=1800
PAUSA_REINICIO=1800 # 30 minutos quando todos forem enviados

# Função para tratar saída com Ctrl+C
cleanup() {
    echo -e "\n🛑 Script interrompido pelo usuário. Total de envios bem‑sucedidos nesta execução: $SUCESSOS"
    exit 0
}
trap cleanup SIGINT SIGTERM

# ----------------------------------------------------------------------
# FUNÇÃO: preparar_csv
# Garante que o CSV esteja no formato "phone_number,enviado,data_envio"
# com cabeçalho. Se o arquivo tiver apenas números, converte automaticamente.
# ----------------------------------------------------------------------
preparar_csv() {
    if [ ! -f "$ARQUIVO_CSV" ]; then
        echo "❌ Arquivo $ARQUIVO_CSV não encontrado!"
        exit 1
    fi

    # Verifica quantas colunas tem a primeira linha (ignorando linhas vazias)
    primeiralinha=$(head -n1 "$ARQUIVO_CSV" | grep -v '^[[:space:]]*$' | head -1)
    if [ -z "$primeiralinha" ]; then
        echo "❌ Arquivo CSV vazio!"
        exit 1
    fi

    num_colunas=$(echo "$primeiralinha" | awk -F',' '{print NF}')
    
    # Caso 1: arquivo com 1 coluna (apenas números)
    if [ "$num_colunas" -eq 1 ]; then
        echo "📄 Arquivo com uma coluna detectado. Convertendo para o formato padrão (phone_number,enviado,data_envio)..."
        temp_csv=$(mktemp)
        echo "phone_number,enviado,data_envio" > "$temp_csv"
        # Adiciona cada número com os campos enviado e data vazios
        awk -F',' 'NF>0 {print $1",,"}' "$ARQUIVO_CSV" >> "$temp_csv"
        mv "$temp_csv" "$ARQUIVO_CSV"
        echo "✅ Arquivo convertido com sucesso."
    
    # Caso 2: arquivo com 3 colunas mas sem cabeçalho (primeira linha parece número)
    elif [ "$num_colunas" -eq 3 ]; then
        if ! echo "$primeiralinha" | grep -qi "phone_number"; then
            echo "📄 Arquivo com três colunas mas sem cabeçalho. Adicionando cabeçalho..."
            temp_csv=$(mktemp)
            echo "phone_number,enviado,data_envio" > "$temp_csv"
            cat "$ARQUIVO_CSV" >> "$temp_csv"
            mv "$temp_csv" "$ARQUIVO_CSV"
            echo "✅ Cabeçalho adicionado."
        else
            echo "✅ Arquivo já está no formato correto (com cabeçalho)."
        fi
    else
        echo "❌ Formato de CSV não reconhecido. Deve ter 1 ou 3 colunas."
        exit 1
    fi
}

# ----------------------------------------------------------------------
# FUNÇÃO: resetar_csv
# Reseta as colunas "enviado" e "data_envio" para vazio, mantendo cabeçalho e números
# ----------------------------------------------------------------------
resetar_csv() {
    echo "🔄 Resetando marcações do CSV para novo ciclo..."
    temp_csv=$(mktemp)
    echo "phone_number,enviado,data_envio" > "$temp_csv"
    # Pega apenas a primeira coluna (números) e adiciona as colunas vazias
    tail -n +2 "$ARQUIVO_CSV" | cut -d',' -f1 | awk '{print $1",,"}' >> "$temp_csv"
    mv "$temp_csv" "$ARQUIVO_CSV"
    echo "✅ CSV resetado. Pronto para novo ciclo."
}

# ----------------------------------------------------------------------
# FUNÇÃO: contar_nao_enviados
# Retorna o número de linhas (números) que ainda não foram enviados (enviado != "SIM")
# ----------------------------------------------------------------------
contar_nao_enviados() {
    tail -n +2 "$ARQUIVO_CSV" | awk -F',' '{
        gsub(/^[[:space:]]+|[[:space:]]+$/, "", $2);
        if ($2 != "SIM") print
    }' | wc -l
}

# ----------------------------------------------------------------------
# FUNÇÃO: listar_nao_enviados
# Retorna lista de números não enviados (phone_number)
# ----------------------------------------------------------------------
listar_nao_enviados() {
    tail -n +2 "$ARQUIVO_CSV" | awk -F',' '{
        gsub(/^[[:space:]]+|[[:space:]]+$/, "", $1);
        gsub(/^[[:space:]]+|[[:space:]]+$/, "", $2);
        if ($2 != "SIM") print $1
    }'
}

# ----------------------------------------------------------------------
# FUNÇÃO: marcar_como_enviado
# Marca um número como "SIM" e coloca a data/hora atual
# ----------------------------------------------------------------------
marcar_como_enviado() {
    local phone="$1"
    local now=$(date +"%Y-%m-%d %H:%M")
    
    temp_csv=$(mktemp)
    awk -F, -v OFS=',' -v phone="$phone" -v now="$now" '
        NR==1 {print; next}
        {
            # Remove espaços do primeiro campo para comparar
            gsub(/^[[:space:]]+|[[:space:]]+$/, "", $1);
            if ($1 == phone) {
                $2 = "SIM";
                $3 = now;
            }
            print
        }
    ' "$ARQUIVO_CSV" > "$temp_csv"
    mv "$temp_csv" "$ARQUIVO_CSV"
}

# ----------------------------------------------------------------------
# FUNÇÃO: simular_digitacao
# ----------------------------------------------------------------------
simular_digitacao() {
    local phone="$1"
    local state="$2"  # composing, paused
    
    echo "✍️  Iniciando 'digitando...' para $phone"
    resposta_presence=$(curl -s -w "\n%{http_code}" -X POST -H "Token: $TOKEN" -H "Content-Type: application/json" \
        --data "{\"Phone\":\"$phone\",\"State\":\"$state\",\"Media\":\"text\"}" \
        "$PRESENCE_URL")
    
    codigo_presence=$(echo "$resposta_presence" | tail -n1)
    corpo_presence=$(echo "$resposta_presence" | sed '$d')
    
    if [ "$codigo_presence" -ne 200 ]; then
        echo "❌ Erro no presence ($state): $codigo_presence - $corpo_presence"
        return 1
    fi
    
    return 0
}

# ----------------------------------------------------------------------
# FUNÇÃO: verificar_e_reiniciar_pm2
# Verifica se o erro é de transação SQL e reinicia o PM2 se necessário
# ----------------------------------------------------------------------
verificar_e_reiniciar_pm2() {
    local erro="$1"
    
    # Verifica se o erro contém a mensagem específica de transação SQL
    if echo "$erro" | grep -q "cannot start a transaction within a transaction"; then
        echo "🔄 Erro de transação SQL detectado. Reiniciando PM2 wuzapi..."
        pm2 restart wuzapi
        echo "⏳ Aguardando 10 segundos para o wuzapi reiniciar..."
        sleep 10
        return 0  # Indica que reiniciou
    fi
    return 1  # Não reiniciou
}

# ----------------------------------------------------------------------
# FUNÇÃO: enviar_imagem
# ----------------------------------------------------------------------
enviar_imagem() {
    local phone="$1"
    
    # Codificar imagem para base64
    imagem_base64=$(base64 -w 0 "$IMAGEM_PATH" 2>/dev/null || base64 "$IMAGEM_PATH" 2>/dev/null)
    
    if [ -z "$imagem_base64" ]; then
        echo "❌ Erro ao codificar imagem em base64"
        return 1
    fi
    
    # Detectar tipo MIME
    extensao=$(echo "$IMAGEM_PATH" | awk -F. '{print tolower($NF)}')
    case "$extensao" in
        jpg|jpeg) mime_type="image/jpeg" ;;
        png)      mime_type="image/png" ;;
        gif)      mime_type="image/gif" ;;
        webp)     mime_type="image/webp" ;;
        *)        mime_type="image/jpeg" ;;
    esac
    
    imagem_data_uri="data:${mime_type};base64,${imagem_base64}"
    
    # Criar JSON temporário
    temp_json=$(mktemp)
    temp_image=$(mktemp)
    echo -n "$imagem_data_uri" > "$temp_image"
    
    jq -n \
        --arg phone "$phone" \
        --arg caption "$LEGENDA" \
        --rawfile image "$temp_image" \
        '{"Phone":$phone,"Caption":$caption,"Image":$image}' > "$temp_json"
    
    resposta=$(curl -s -w "\n%{http_code}" -X POST -H "Token: $TOKEN" -H "Content-Type: application/json" \
        --data "@$temp_json" \
        "$API_URL")
    
    rm -f "$temp_json" "$temp_image"
    
    codigo_http=$(echo "$resposta" | tail -n1)
    corpo=$(echo "$resposta" | sed '$d')
    
    if [ "$codigo_http" -eq 200 ]; then
        echo "✅ Imagem enviada para $phone"
        return 0
    else
        echo "❌ Falha ao enviar imagem para $phone: $corpo (HTTP $codigo_http)"
        
        # Verificar se é erro de transação SQL e tentar reiniciar
        if verificar_e_reiniciar_pm2 "$corpo"; then
            echo "🔄 Tentando enviar imagem novamente após reiniciar PM2..."
            sleep 2
            # Tentar novamente após reiniciar
            resposta_retry=$(curl -s -w "\n%{http_code}" -X POST -H "Token: $TOKEN" -H "Content-Type: application/json" \
                --data "@$temp_json" \
                "$API_URL")
            
            codigo_http_retry=$(echo "$resposta_retry" | tail -n1)
            corpo_retry=$(echo "$resposta_retry" | sed '$d')
            
            if [ "$codigo_http_retry" -eq 200 ]; then
                echo "✅ Imagem enviada com sucesso na segunda tentativa para $phone"
                return 0
            else
                echo "❌ Falha na segunda tentativa para $phone: $corpo_retry (HTTP $codigo_http_retry)"
            fi
        fi
        
        return 1
    fi
}

# ----------------------------------------------------------------------
# FUNÇÃO: enviar_texto
# ----------------------------------------------------------------------
enviar_texto() {
    local phone="$1"
    local mensagem="$2"
    
    resposta=$(curl -s -w "\n%{http_code}" -X POST -H "Token: $TOKEN" -H "Content-Type: application/json" \
        --data "{\"Phone\":\"$phone\",\"Body\":\"$mensagem\"}" \
        "$TEXT_URL")
    
    codigo_http=$(echo "$resposta" | tail -n1)
    corpo=$(echo "$resposta" | sed '$d')
    
    if [ "$codigo_http" -eq 200 ]; then
        echo "✅ Mensagem de rodapé enviada para $phone"
        return 0
    else
        echo "❌ Falha ao enviar mensagem de rodapé para $phone: $corpo (HTTP $codigo_http)"
        
        # Verificar se é erro de transação SQL e tentar reiniciar
        if verificar_e_reiniciar_pm2 "$corpo"; then
            echo "🔄 Tentando enviar mensagem de rodapé novamente após reiniciar PM2..."
            sleep 2
            # Tentar novamente após reiniciar
            resposta_retry=$(curl -s -w "\n%{http_code}" -X POST -H "Token: $TOKEN" -H "Content-Type: application/json" \
                --data "{\"Phone\":\"$phone\",\"Body\":\"$mensagem\"}" \
                "$TEXT_URL")
            
            codigo_http_retry=$(echo "$resposta_retry" | tail -n1)
            corpo_retry=$(echo "$resposta_retry" | sed '$d')
            
            if [ "$codigo_http_retry" -eq 200 ]; then
                echo "✅ Mensagem de rodapé enviada com sucesso na segunda tentativa para $phone"
                return 0
            else
                echo "❌ Falha na segunda tentativa para $phone: $corpo_retry (HTTP $codigo_http_retry)"
            fi
        fi
        
        return 1
    fi
}

# ----------------------------------------------------------------------
# INÍCIO DO SCRIPT
# ----------------------------------------------------------------------
preparar_csv

echo "🚀 Iniciando disparo contínuo com controle no CSV. Pressione Ctrl+C para parar."
echo "📱 Serão enviadas 2 mensagens por número: imagem + rodapé"
echo "----------------------------------------------"

while true; do
    # Verificar quantos números ainda não foram enviados
    nao_enviados=$(contar_nao_enviados)
    
    if [ "$nao_enviados" -eq 0 ]; then
        echo "🏁 Todos os números foram enviados! Aguardando 30 minutos para reiniciar ciclo..."
        sleep $PAUSA_REINICIO
        resetar_csv
        continue
    fi
    
    echo "📊 Números restantes para enviar neste ciclo: $nao_enviados"
    
    # Lista apenas números não enviados
    mapfile -t numeros < <(listar_nao_enviados)
    
    for phone in "${numeros[@]}"; do
        [ -z "$phone" ] && continue
        
        echo "📞 Processando $phone"
        
        # Verificar se a imagem existe
        if [ ! -f "$IMAGEM_PATH" ]; then
            echo "❌ Imagem não encontrada: $IMAGEM_PATH. Envio cancelado para $phone."
            pausa=$PAUSA_PADRAO
            continue
        fi
        
        # ENVIO DA PRIMEIRA MENSAGEM (IMAGEM)
        # Simular digitação para a imagem
        if ! simular_digitacao "$phone" "composing"; then
            echo "❌ Erro no indicador de digitação. Pulando envio para $phone."
            pausa=$PAUSA_PADRAO
        else
            # Enviar imagem
            if enviar_imagem "$phone"; then
                # Pequena pausa entre as mensagens (2-3 segundos)
                echo "⏳ Aguardando 2 segundos para enviar a segunda mensagem..."
                sleep 2
                
                # ENVIO DA SEGUNDA MENSAGEM (RODAPÉ)
                # Parar digitação da imagem e iniciar digitação do texto
                simular_digitacao "$phone" "paused"
                sleep 1
                simular_digitacao "$phone" "composing"
                sleep $INTERVALO_DIGITACAO
                
                # Enviar mensagem de rodapé
                if enviar_texto "$phone" "$MSG_RODAPE"; then
                    # Parar digitação
                    simular_digitacao "$phone" "paused"
                    
                    # Marcar como enviado no CSV
                    marcar_como_enviado "$phone"
                    
                    # Incrementa contador de sucessos
                    ((SUCESSOS++))
                    
                    # Gera pausa aleatória entre PAUSA_MIN e PAUSA_MAX segundos
                    pausa=$(( RANDOM % (PAUSA_MAX - PAUSA_MIN + 1) + PAUSA_MIN ))
                    echo "⏱️  Pausa aleatória de $((pausa / 60)) minutos e $((pausa % 60)) segundos"
                else
                    pausa=$PAUSA_PADRAO
                fi
            else
                pausa=$PAUSA_PADRAO
            fi
        fi
        
        # Aguardar o intervalo definido
        echo "⏳ Aguardando $((pausa / 60)) minuto(s) e $((pausa % 60)) segundo(s) antes do próximo envio..."
        for ((i=pausa; i>0; i--)); do
            echo -ne "⏱️  Próximo envio em: ${i}s\033[0K\r"
            sleep 1
        done
        echo ""
        
        # Verificar novamente se ainda há números não enviados (pode ter sido o último)
        nao_enviados=$(contar_nao_enviados)
        if [ "$nao_enviados" -eq 0 ]; then
            echo "🏁 Todos os números foram enviados! Interrompendo ciclo atual."
            break
        fi
    done
done
