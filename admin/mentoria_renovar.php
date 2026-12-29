<?php
session_start();
require_once '../config.php';

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id'])) {
    $id = (int)$_POST['id'];
    $conn = connectDB();
    $ltv_vitalicios = (float)getSetting('ltv_vitalicios', '5000');
    
    // Pega os dados atuais do aluno (incluindo telefone!)
    $stmt = $conn->prepare("SELECT * FROM mentoria_alunos WHERE id = :id");
    $stmt->execute(['id' => $id]);
    $aluno = $stmt->fetch();
    
    if ($aluno) {
        $dataAtual = new DateTime($aluno['proximo_vencimento']);
        
        // Adiciona 1 mês
        $dataAtual->modify('+1 month');
        $novaData = $dataAtual->format('Y-m-d');
        
        // Incrementa o valor total investido
        $novoTotal = (float)$aluno['total_investido'] + (float)$aluno['valor_mensalidade'];
        
        // Checa se virou Vitalício ou volta a ser Ativo
        $novoStatusAluno = $aluno['status_aluno'];
        $mensagemExtra = "";
        if ($novoStatusAluno !== 'Vitalício' && $novoTotal >= $ltv_vitalicios) {
            $novoStatusAluno = 'Vitalício';
            $mensagemExtra = " 🏆 PARABÉNS! O aluno atingiu R$ " . number_format($ltv_vitalicios, 0, ',', '.') . " e virou VITALÍCIO!";
        } elseif ($novoStatusAluno !== 'Vitalício') {
            // Qualquer aluno (Comunidade, Inativo, Suspenso ou já Ativo) com pagamento confirmado volta/permanece como Ativo
            $novoStatusAluno = 'Ativo';
        }
        
        $statusPagamento = ($novoStatusAluno === 'Vitalício') ? 'Isento' : 'Pago';
        
        // Renova: Joga a data pra frente, soma o LTV, atualiza status financeiro
        $stmtUpdate = $conn->prepare("UPDATE mentoria_alunos SET proximo_vencimento = :data, status_pagamento = :status_pagamento, total_investido = :total, status_aluno = :status_aluno WHERE id = :id");
        $stmtUpdate->execute(['data' => $novaData, 'status_pagamento' => $statusPagamento, 'total' => $novoTotal, 'status_aluno' => $novoStatusAluno, 'id' => $id]);

        // Rastreamento de Churn / Periodos de Atividade
        require_once __DIR__ . '/../includes/periodos_helper.php';
        if ($aluno['status_aluno'] !== 'Ativo' && $novoStatusAluno === 'Ativo') {
            registrar_entrada_periodo($conn, $id);
        } elseif ($aluno['status_aluno'] === 'Ativo' && $novoStatusAluno === 'Vitalício') {
            registrar_saida_periodo($conn, $id, 'vitalicio', 'LTV atingido na renovação');
        }

        // ============================================================
        // RENOVAR DEPENDENTES FINANCEIROS (ex: espôsa, filho)
        // Se este aluno é um titular, renova todos os dependentes dele
        // com a mesma data de vencimento.
        // ============================================================
        $dependentesRenovados = [];
        try {
            $stmtDep = $conn->prepare("
                SELECT id, nome, status_aluno FROM mentoria_alunos
                WHERE responsavel_financeiro_id = ? AND status_aluno IN ('Ativo', 'Comunidade', 'Inativo', 'Suspenso')
            ");
            $stmtDep->execute([$id]);
            $dependentes = $stmtDep->fetchAll();
            foreach ($dependentes as $dep) {
                $conn->prepare("UPDATE mentoria_alunos SET proximo_vencimento = ?, status_pagamento = 'Pago', status_aluno = 'Ativo' WHERE id = ?")
                     ->execute([$novaData, $dep['id']]);
                $dependentesRenovados[] = $dep['nome'];
                if (($dep['status_aluno'] ?? '') !== 'Ativo') {
                    registrar_entrada_periodo($conn, $dep['id']);
                }
            }
        } catch (Exception $e) { /* falha silenciosa — não interrompe o fluxo */ }

        // ==========================================
        // ==========================================
        require_once '../includes/whatsapp_helper.php';
        
        $primeiroNome = trim(explode(' ', $aluno['nome'])[0]);
        $novaDataFormatada = date('d/m/Y', strtotime($novaData));
        
        $alunoLang = $aluno['lang_id'] ?? 'en';
        
        // Busca a mensagem de Agradecimento no BD para o idioma do aluno
        $stmtMsg = $conn->prepare("SELECT * FROM mentoria_mensagens WHERE cenario = 'Confirmação de Pagamento' AND lang_id = ? LIMIT 1");
        $stmtMsg->execute([$alunoLang]);
        $msgConfig = $stmtMsg->fetch();
        if (!$msgConfig && $alunoLang !== 'en') {
            $stmtMsg->execute(['en']);
            $msgConfig = $stmtMsg->fetch();
        }
        
        $ativo_whats = 1;
        $ativo_telegram = 1;
        
        if ($msgConfig) {
            $textoAgradecimento = str_replace(['{nome}', '{data}'], [$primeiroNome, $novaDataFormatada], $msgConfig['texto']);
            $ativo_whats = (int)$msgConfig['ativo'];
            $ativo_telegram = isset($msgConfig['ativo_telegram']) ? (int)$msgConfig['ativo_telegram'] : 1;
        } else {
            // Se não existir, cria a mensagem no BD
            $textoPadrao = ($alunoLang === 'es')
                ? "🤖 MENSAJE AUTOMÁTICO:\n\n¡Hola {nome}! Pasando para confirmar que recibimos tu pago y tu renovación ya está garantizada en el sistema. 🎉\n\n¡Muchas gracias por seguir con nosotros! Tu próximo vencimiento quedó para el {data}.\n\nCualquier duda, ¡aquí estoy para ayudarte!"
                : "🤖 MENSAGEM AUTOMÁTICA:\n\nFala {nome}! Passando para confirmar que o seu pagamento foi recebido e a sua renovação já está garantida no sistema! 🎉\n\nMuito obrigado por continuar com a gente. Seu próximo vencimento ficou para {data}.\n\nQualquer dúvida, é só me chamar!";
            $stmtInsert = $conn->prepare("INSERT INTO mentoria_mensagens (cenario, dias_antes, texto, ativo, ativo_telegram, lang_id) VALUES ('Confirmação de Pagamento', -999, ?, 1, 1, ?)");
            $stmtInsert->execute([$textoPadrao, $alunoLang]);
            $textoAgradecimento = str_replace(['{nome}', '{data}'], [$primeiroNome, $novaDataFormatada], $textoPadrao);
        }
        
        $telefoneLimpo = preg_replace('/\D/', '', $aluno['telefone']);
        if (strlen($telefoneLimpo) <= 11) {
            $telefoneLimpo = "55" . $telefoneLimpo;
        }
        
        // Disparo via WhatsApp (síncrono com confirmação real de entrega)
        $whatsStatusMsg = '';
        $whatsOk = false;
        $whatsErro = '';
        if ($ativo_whats === 1) {
            $resWhats = enviarWhatsApp($telefoneLimpo, $textoAgradecimento, 'mentoria_renovar', null, 'high', null, true);
            $whatsCode = $resWhats['httpCode'] ?? 0;
            $whatsOk = ($resWhats['success'] ?? false) && !empty($resWhats['data']['delivered']);
            if ($whatsOk) {
                $whatsStatusMsg = ' WhatsApp: entregue com sucesso.';
            } else {
                $whatsErro = $resWhats['error'] ?? ($resWhats['data']['error'] ?? 'Entrega não confirmada pelo WhatsApp');
                $whatsStatusMsg = " ⚠️ ATENÇÃO: WhatsApp FALHOU (HTTP {$whatsCode} | {$whatsErro}) — envie manualmente!";
            }
        }
        
        // Disparo via Telegram (Relay Manual)
        if ($ativo_telegram === 1) {
            $telegramToken = $_ENV['TELEGRAM_COBRANCA_BOT_TOKEN'] ?? getenv('TELEGRAM_COBRANCA_BOT_TOKEN');
            $telegramChatId = $_ENV['TELEGRAM_COBRANCA_CHAT_ID'] ?? getenv('TELEGRAM_COBRANCA_CHAT_ID');
            $masterToggle = (int)getSetting('telegram_cobranca_ativo', '0');
            
            if ($masterToggle === 1 && $telegramToken && $telegramChatId) {
                $pixKey = ($alunoLang === 'en') ? 'mentoria_pix_footer' : 'mentoria_pix_footer_' . $alunoLang;
                $pix_footer = getSetting($pixKey, getSetting('mentoria_pix_footer', "🔑 Chave PIX: 01811018157\nCarlos"));
                $textoFinalWhats = $textoAgradecimento . "\n\n" . trim($pix_footer);
                $statusWhatsTelegram = ($ativo_whats !== 1)
                    ? "⚪ WhatsApp automático desativado"
                    : ($whatsOk
                        ? "✅ WhatsApp: ENTREGUE automaticamente"
                        : "🚨 WhatsApp: FALHOU (`{$whatsErro}`) — envie manualmente!");
                
                $msgTelegram = "🔔 *AVISO DE COBRANÇA — Relay Manual*\n";
                $msgTelegram .= "─────────────────────────────\n";
                $msgTelegram .= "👤 Aluno: *{$aluno['nome']}*\n";
                $msgTelegram .= "🌐 Mentoria: *" . strtoupper($alunoLang) . "*\n";
                $msgTelegram .= "📱 WhatsApp: `+{$telefoneLimpo}`\n";
                $msgTelegram .= "📅 Vencimento: {$novaDataFormatada} (RENOVADO)\n";
                $msgTelegram .= "📋 Cenário: *Confirmação de Pagamento*\n";
                $msgTelegram .= "📡 Status: {$statusWhatsTelegram}\n";
                $msgTelegram .= "─────────────────────────────\n";
                $msgTelegram .= "*Texto para copiar e enviar:*\n\n";
                $msgTelegram .= "```\n" . $textoFinalWhats . "\n```\n";
                $msgTelegram .= "─────────────────────────────\n";
                $msgTelegram .= "💡 _Copie o texto acima e o número de telefone para enviar pelo seu WhatsApp pessoal._\n";
                $msgTelegram .= "🔗 [Abrir Chat de {$primeiroNome}](https://wa.me/{$telefoneLimpo})";
                
                $url = "https://api.telegram.org/bot{$telegramToken}/sendMessage";
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_POST, 1);
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
                    'chat_id' => $telegramChatId,
                    'text' => $msgTelegram,
                    'parse_mode' => 'Markdown',
                    'disable_web_page_preview' => true
                ]));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_exec($ch);
                curl_close($ch);
            }
        }
        // ==========================================
        
        // Monta mensagem de dep com nomes se houver
        $depMsg = '';
        if (!empty($dependentesRenovados)) {
            $depMsg = ' Dependentes também renovados: ' . implode(', ', $dependentesRenovados) . '.';
        }

        // Enriquece mensagem Telegram com dependentes
        if (!empty($dependentesRenovados) && $ativo_telegram === 1 && $masterToggle === 1 && $telegramToken && $telegramChatId) {
            $depLine = "👨‍👩‍👧 Dependentes renovados: *" . implode(', ', $dependentesRenovados) . "*\n";
            // Injeta antes do separador final
            $msgTelegram = str_replace("─────────────────────────────\n*Texto para copiar", $depLine . "─────────────────────────────\n*Texto para copiar", $msgTelegram);
        }

        header('Location: mentoria.php?lang=' . urlencode($alunoLang) . '&msg=Pagamento Registrado! O aluno ' . urlencode($aluno['nome']) . ' foi renovado. Novo vencimento: ' . date('d/m/Y', strtotime($novaData)) . '.' . urlencode($mensagemExtra . $depMsg . $whatsStatusMsg));
        exit;
    }
}
header('Location: mentoria.php?msg=Erro ao registrar pagamento.');
exit;
?>
