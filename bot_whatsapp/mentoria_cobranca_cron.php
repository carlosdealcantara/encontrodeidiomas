<?php
/**
 * ============================================================
 * MOTOR DA MENTORIA - CRON JOB DE COBRANÇAS
 * ============================================================
 * Restaurado do commit 1c793edb21ce289f8ea3d49748bda2dd19a3e907
 * Chamado pelo master_cron.php diariamente.
 */

require_once __DIR__ . '/../config.php';

$token_secreto = '83x9aZ2pLQw1';
$is_cli = (php_sapi_name() === 'cli');

if (!$is_cli && (!isset($_GET['token']) || $_GET['token'] !== $token_secreto)) {
    http_response_code(403);
    die("Acesso Negado.");
}
require_once __DIR__ . '/../includes/whatsapp_helper.php';
require_once __DIR__ . '/../includes/mentoria_pricing_helper.php';

$conn = connectDB();

if (isset($_GET['clear_logs']) && $_GET['clear_logs'] == '1') {
    $conn->exec("DELETE FROM mentoria_logs WHERE data_disparo = CURRENT_DATE");
    echo "<div style='background: #ffeb3b; padding: 15px; margin-bottom: 20px;'>⚠️ Logs de hoje foram APAGADOS! O sistema tentará reenviar todas as mensagens pendentes de hoje.</div>";
}

$conn->exec("
    CREATE TABLE IF NOT EXISTS mentoria_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        aluno_id INT NOT NULL,
        mensagem_id INT NOT NULL,
        data_disparo DATE NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )
");

echo "<h2>Iniciando Varredura do Motor de Cobranças (Cron Job)</h2>";

$conn->exec("
    UPDATE mentoria_alunos 
    SET status_pagamento = 'Pendente' 
    WHERE status_aluno = 'Ativo' 
    AND status_pagamento = 'Pago' 
    AND DATEDIFF(proximo_vencimento, CURRENT_DATE) <= 3
    AND responsavel_financeiro_id IS NULL
");

// Sincroniza o status_pagamento e proximo_vencimento dos dependentes com seus respectivos titulares
$conn->exec("
    UPDATE mentoria_alunos dep
    JOIN mentoria_alunos tit ON dep.responsavel_financeiro_id = tit.id
    SET dep.status_pagamento   = tit.status_pagamento,
        dep.proximo_vencimento = tit.proximo_vencimento
    WHERE dep.responsavel_financeiro_id IS NOT NULL
      AND dep.status_aluno = 'Ativo'
");

$default_pix_footer = getSetting('mentoria_pix_footer', "🔑 Chave PIX: 01811018157\nCarlos");

$stmtMsgs = $conn->query("SELECT * FROM mentoria_mensagens WHERE ativo = 1");
$mensagensAtivas = $stmtMsgs->fetchAll();
if(count($mensagensAtivas) === 0) {
    die("Nenhuma mensagem ativada no painel. Abortando.");
}

// Mapa organizado por idioma e dias_antes: $mensagensMap[lang_id][dias_antes]
$mensagensMap = [];
foreach($mensagensAtivas as $m) {
    $lang = !empty($m['lang_id']) ? $m['lang_id'] : 'en';
    $mensagensMap[$lang][$m['dias_antes']] = $m;
}

$activeLangs = ['en'];
try {
    $resLangs = $conn->query("SELECT lang_id FROM mentoria_langs WHERE ativo = 1")->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($resLangs)) $activeLangs = $resLangs;
} catch (Exception $e) {}

$stmtAlunos = $conn->query("
    SELECT * FROM mentoria_alunos 
    WHERE (
        (status_aluno = 'Ativo' AND status_pagamento IN ('Pendente', 'Suspenso'))
        OR
        (status_aluno = 'Comunidade' AND status_pagamento = 'Suspenso')
    )
");
$alunos = $stmtAlunos->fetchAll();

$hoje = new DateTime();
$hoje->setTime(0,0,0);
$dataDisparo = $hoje->format('Y-m-d');

$sucessos = 0;

foreach ($alunos as $aluno) {
    $alunoLang = !empty($aluno['lang_id']) ? $aluno['lang_id'] : 'en';
    if (!in_array($alunoLang, $activeLangs)) {
        continue;
    }
    // Dependentes financeiros não recebem cobrança direta.
    // Quem cobra é o responsavel financeiro (titular).
    if (!empty($aluno['responsavel_financeiro_id'])) {
        echo "<p>⏭️ Pulando {$aluno['nome']}: aluno dependente de responsavel ID={$aluno['responsavel_financeiro_id']}.</p>";
        continue;
    }

    if(strpos($aluno['proximo_vencimento'], '-0001') !== false || substr($aluno['proximo_vencimento'], 0, 4) == '1900') {
        continue;
    }
    
    $vencimento = new DateTime($aluno['proximo_vencimento']);
    $vencimento->setTime(0,0,0);
    
    $diff = $hoje->diff($vencimento);
    $diasFaltando = (int)$diff->format('%R%a'); 
    
    $alunoLang = !empty($aluno['lang_id']) ? $aluno['lang_id'] : 'en';
    
    // Procura mensagem para o idioma do aluno; fallback para 'en' se não existir
    $msgConfig = $mensagensMap[$alunoLang][$diasFaltando] ?? $mensagensMap['en'][$diasFaltando] ?? null;

    if ($msgConfig) {
        $msgId = $msgConfig['id'];
        $alunoId = $aluno['id'];
        
        $stmtCheck = $conn->prepare("SELECT id FROM mentoria_logs WHERE aluno_id = ? AND mensagem_id = ? AND data_disparo = ?");
        $stmtCheck->execute([$alunoId, $msgId, $dataDisparo]);
        
        if ($stmtCheck->rowCount() === 0) {
            $pixKey = ($alunoLang === 'en') ? 'mentoria_pix_footer' : 'mentoria_pix_footer_' . $alunoLang;
            $pix_footer = getSetting($pixKey, $default_pix_footer);

            $valorMensalidadeAluno = !empty($aluno['valor_mensalidade']) ? (float)$aluno['valor_mensalidade'] : 0;
            $diasAtrasoAbs = abs(min(0, $diasFaltando));

            // Detecta se é aluno de teste
            $isAlunoTeste = (
                !empty($aluno['is_test']) ||
                (isset($aluno['observacoes']) && stripos($aluno['observacoes'], '[TESTE]') !== false) ||
                (isset($_GET['modo_teste']) && $_GET['modo_teste'] == '1')
            );

            $dadosCalculo = calcularCondicoesAtraso($valorMensalidadeAluno, $alunoLang, $diasAtrasoAbs, $isAlunoTeste);

            $valorAntigoFmt     = formatarMoedaMentoria($dadosCalculo['valor_antigo']);
            $valorReajustadoFmt = formatarMoedaMentoria($dadosCalculo['valor_reajustado']);
            $multaBaseFmt       = formatarMoedaMentoria($dadosCalculo['multa_base']);
            $multaTotalFmt      = formatarMoedaMentoria($dadosCalculo['multa_total']);
            $valorTabelaFmt     = formatarMoedaMentoria($dadosCalculo['valor_tabela']);
            $idiomaNome         = ($alunoLang === 'es') ? 'Espanhol' : 'Inglês';
            $urlSite            = ($alunoLang === 'es') ? 'https://viaei.com/mentoria/espanhol/' : 'https://viaei.com/mentoria/ingles/';

            $primeiroNome = trim(explode(' ', $aluno['nome'])[0]);

            $textoFinal = str_replace(
                [
                    '{nome}',
                    '{valor}',
                    '{valor_antigo}',
                    '{valor_reajustado}',
                    '{multa_base}',
                    '{multa_total}',
                    '{dias_atraso}',
                    '{idioma}',
                    '{url_site}',
                    '{pix}'
                ],
                [
                    $primeiroNome,
                    $valorReajustadoFmt,
                    $valorAntigoFmt,
                    $valorReajustadoFmt,
                    $multaBaseFmt,
                    $multaTotalFmt,
                    (string)$diasAtrasoAbs,
                    $idiomaNome,
                    $urlSite,
                    trim($pix_footer)
                ],
                $msgConfig['texto']
            );

            // Anexa rodapé PIX se não tiver a tag {pix}
            if (strpos($msgConfig['texto'], '{pix}') === false) {
                $textoFinal .= "\n\n" . trim($pix_footer);
            }
            
            $telefoneLimpo = preg_replace('/\D/', '', $aluno['telefone']);
            if (strlen($telefoneLimpo) <= 11) {
                $telefoneLimpo = "55" . $telefoneLimpo;
            }
            
            $result = enviarWhatsApp($telefoneLimpo, $textoFinal, 'mentoria_cron', null, 'normal', null, true);
            $httpcode = $result['httpCode'] ?? 0;
            $delivered = ($result['success'] ?? false) && !empty($result['data']['delivered']);
            $response = json_encode($result);
            
            if ($httpcode >= 200 && $httpcode < 300 && $delivered) {
                $stmtLog = $conn->prepare("INSERT INTO mentoria_logs (aluno_id, mensagem_id, data_disparo) VALUES (?, ?, ?)");
                $stmtLog->execute([$alunoId, $msgId, $dataDisparo]);
                echo "<p>✅ Mensagem ({$msgConfig['cenario']} - {$alunoLang}) ENTREGUE para {$aluno['nome']} (Status API: {$httpcode})</p>";
                $sucessos++;
            } else {
                $erroDetalhe = $result['error'] ?? ($result['data']['error'] ?? 'Entrega não confirmada pelo WhatsApp');
                echo "<p>❌ Erro ao entregar para {$aluno['nome']}. API retornou Status: {$httpcode}. Erro: " . htmlspecialchars($erroDetalhe) . " | Resposta: " . htmlspecialchars($response) . "</p>";

                // Alerta imediato no Telegram para evitar kick indevido sem aviso
                try {
                    $telegramToken = $_ENV['TELEGRAM_COBRANCA_BOT_TOKEN'] ?? getenv('TELEGRAM_COBRANCA_BOT_TOKEN');
                    $telegramChatId = $_ENV['TELEGRAM_COBRANCA_CHAT_ID'] ?? getenv('TELEGRAM_COBRANCA_CHAT_ID');
                    if ($telegramToken && $telegramChatId) {
                        $msgAlerta = "⚠️ *FALHA NO ENVIO DE LEMBRETE DE COBRANÇA*\n";
                        $msgAlerta .= "─────────────────────────────\n";
                        $msgAlerta .= "👤 Aluno: *{$aluno['nome']}* (ID {$alunoId})\n";
                        $msgAlerta .= "🌐 Mentoria: *" . strtoupper($alunoLang) . "*\n";
                        $msgAlerta .= "📱 WhatsApp: `+{$telefoneLimpo}`\n";
                        $msgAlerta .= "📋 Cenário: *{$msgConfig['cenario']}*\n";
                        $msgAlerta .= "❌ Erro: `{$erroDetalhe}` (HTTP {$httpcode})\n";
                        $msgAlerta .= "ℹ️ *Não foi registrado em `mentoria_logs`* (kick automático protegido).\n";
                        $msgAlerta .= "─────────────────────────────\n";
                        $msgAlerta .= "🔗 [Abrir Chat de {$primeiroNome}](https://wa.me/{$telefoneLimpo})";

                        $chTel = curl_init("https://api.telegram.org/bot{$telegramToken}/sendMessage");
                        curl_setopt($chTel, CURLOPT_POST, 1);
                        curl_setopt($chTel, CURLOPT_POSTFIELDS, http_build_query([
                            'chat_id' => $telegramChatId,
                            'text' => $msgAlerta,
                            'parse_mode' => 'Markdown',
                            'disable_web_page_preview' => true
                        ]));
                        curl_setopt($chTel, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($chTel, CURLOPT_SSL_VERIFYPEER, false);
                        curl_setopt($chTel, CURLOPT_TIMEOUT, 5);
                        curl_exec($chTel);
                        curl_close($chTel);
                    }
                } catch (Throwable $eTel) {}
            }
        } else {
            echo "<p>⏭️ Pulando {$aluno['nome']}: Mensagem ({$msgConfig['cenario']}) já foi enviada hoje.</p>";
        }
    }
}

echo "<h3>Varredura de Cobrança concluída! {$sucessos} mensagens enviadas hoje.</h3>";
?>
