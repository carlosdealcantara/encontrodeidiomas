<?php
session_start();
require_once '../config.php';
require_once '../includes/whatsapp_helper.php';

// Prevenir cache agressivo da Hostinger/LiteSpeed
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

$conn = connectDB();
$msg = null;
$error = null;

// Garante migração de qualquer status legado 'Suspenso' para 'Comunidade'
try {
    $conn->exec("UPDATE mentoria_alunos SET status_aluno = 'Comunidade' WHERE status_aluno = 'Suspenso'");
} catch (Exception $e) {}

// The active tab for redirecting back correctly
$active_tab = $_POST['tab'] ?? $_GET['tab'] ?? 'pagamentos';

// --- MULTI-IDIOMA SETUP ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_mentoria_lang'])) {
    $toggleLang = trim($_POST['toggle_lang_id'] ?? '');
    $newAtivo   = (int)($_POST['new_ativo'] ?? 0) === 1 ? 1 : 0;
    if ($toggleLang !== '') {
        try {
            $stmtToggle = $conn->prepare("UPDATE mentoria_langs SET ativo = :ativo WHERE lang_id = :lang_id");
            $stmtToggle->execute(['ativo' => $newAtivo, 'lang_id' => $toggleLang]);
            header("Location: mentoria.php?lang=" . urlencode($newAtivo ? $toggleLang : 'en') . "&tab=" . urlencode($active_tab) . "&msg=" . urlencode($newAtivo ? "Mentoria ativada!" : "Mentoria desativada!"));
            exit;
        } catch (Exception $e) {
            $error = "Erro ao alterar status da mentoria: " . $e->getMessage();
        }
    }
}

$all_langs = [];
$available_langs = [];
try {
    $all_langs = $conn->query("SELECT lang_id, nome, bandeira, ativo FROM mentoria_langs ORDER BY lang_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $available_langs = array_values(array_filter($all_langs, fn($l) => (int)$l['ativo'] === 1));
} catch (Exception $e) {}
if (empty($available_langs)) {
    $available_langs = [
        ['lang_id' => 'en', 'nome' => 'Inglês', 'bandeira' => '🇺🇸', 'ativo' => 1]
    ];
}
$current_lang = $_POST['lang'] ?? $_GET['lang'] ?? 'en';
$valid_lang_ids = array_column($available_langs, 'lang_id');
if (!in_array($current_lang, $valid_lang_ids)) {
    $current_lang = 'en';
}

// --- LOGIC: PAGAMENTOS E MENSALIDADES ---
if (isset($_GET['toggle_pagamento']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $newStatus = $_GET['toggle_pagamento'] === 'Pago' ? 'Pendente' : 'Pago';
    $stmt = $conn->prepare("UPDATE mentoria_alunos SET status_pagamento = :status WHERE id = :id");
    $stmt->execute(['status' => $newStatus, 'id' => $id]);
    header('Location: mentoria.php?lang=' . urlencode($current_lang) . '&tab=pagamentos&msg=' . urlencode('Status de pagamento atualizado com sucesso'));
    exit;
}

// Salvar mensagens de faturamento
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_cobranca'])) {
    if (isset($_POST['pix_footer'])) {
        $pixSettingKey = ($current_lang === 'en') ? 'mentoria_pix_footer' : 'mentoria_pix_footer_' . $current_lang;
        updateSetting($pixSettingKey, $_POST['pix_footer']);
    }
    
    // Assegura que a coluna ativo_telegram e lang_id existem
    try {
        $conn->exec("ALTER TABLE mentoria_mensagens ADD COLUMN ativo_telegram TINYINT(1) DEFAULT 1");
    } catch (Exception $e) {}
    try {
        $conn->exec("ALTER TABLE mentoria_mensagens ADD COLUMN lang_id VARCHAR(10) NOT NULL DEFAULT 'en'");
    } catch (Exception $e) {}

    if (isset($_POST['msgs']) && is_array($_POST['msgs'])) {
        $stmtUpdateMsg = $conn->prepare("UPDATE mentoria_mensagens SET dias_antes = ?, texto = ?, ativo = ?, ativo_telegram = ? WHERE id = ?");
        foreach ($_POST['msgs'] as $msg_id => $data) {
            $dias = (int)$data['dias'];
            $texto = $data['texto'];
            $ativo = isset($data['ativo']) ? 1 : 0;
            $ativo_telegram = isset($data['ativo_telegram']) ? 1 : 0;
            $stmtUpdateMsg->execute([$dias, $texto, $ativo, $ativo_telegram, $msg_id]);
        }
    }
    $msg = "Mensagens de faturamento salvas com sucesso!";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_telegram_relay'])) {
    $novoEstado = isset($_POST['telegram_cobranca_ativo']) ? 1 : 0;
    updateSetting('telegram_cobranca_ativo', (string)$novoEstado);
    $msg = "Configurações do Telegram Relay salvas com sucesso!";
}

// Alunos filtrados por idioma, com nome do responsavel financeiro e ultimo periodo
$stmt = $conn->prepare("
    SELECT a.*, r.nome AS responsavel_nome,
           p.data_fim AS ultimo_periodo_fim,
           p.tipo_saida AS ultimo_tipo_saida,
           p.id AS ultimo_periodo_id
    FROM mentoria_alunos a
    LEFT JOIN mentoria_alunos r ON a.responsavel_financeiro_id = r.id
    LEFT JOIN (
        SELECT mp1.*
        FROM mentoria_periodos mp1
        INNER JOIN (
            SELECT aluno_id, MAX(id) AS max_id
            FROM mentoria_periodos
            GROUP BY aluno_id
        ) mp2 ON mp1.id = mp2.max_id
    ) p ON a.id = p.aluno_id
    WHERE a.lang_id = ?
    ORDER BY
        CASE WHEN a.status_aluno = 'Ativo' THEN 1 ELSE 2 END ASC,
        a.proximo_vencimento ASC
");
$stmt->execute([$current_lang]);
$alunos = $stmt->fetchAll();

// Monta mapa: titular_id => lista de nomes de dependentes
$dependentesMap = [];
foreach ($alunos as $a) {
    if (!empty($a['responsavel_financeiro_id'])) {
        $depNome = trim(explode(' ', $a['nome'])[0]);
        $dependentesMap[(int)$a['responsavel_financeiro_id']][] = $depNome;
    }
}

// Pega os templates de cobrança para o idioma selecionado
$stmtMsgs = $conn->prepare("SELECT * FROM mentoria_mensagens WHERE lang_id = ? ORDER BY dias_antes DESC");
$stmtMsgs->execute([$current_lang]);
$mensagens_cobranca = $stmtMsgs->fetchAll();
// Fallback se não encontrar templates do idioma
if (empty($mensagens_cobranca) && $current_lang !== 'en') {
    $stmtMsgs->execute(['en']);
    $mensagens_cobranca = $stmtMsgs->fetchAll();
}

$pixSettingKey = ($current_lang === 'en') ? 'mentoria_pix_footer' : 'mentoria_pix_footer_' . $current_lang;
$pix_footer_atual = getSetting($pixSettingKey, getSetting('mentoria_pix_footer', "🔑 Chave PIX: 01811018157\nCarlos"));
$ltv_vitalicios = getSetting('ltv_vitalicios', '5000');

// --- LOGIC: MENSAGENS (Automações do Clube) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sync_groups'])) {
    $res = sendBaileysRequest('/groups', null, 'GET');
    if ($res['success'] && is_array($res['data'])) {
        $cache_file = __DIR__ . '/groups_cache.json';
        file_put_contents($cache_file, json_encode($res['data'], JSON_UNESCAPED_UNICODE));
        $msg = "Lista de grupos sincronizada com sucesso do WhatsApp! (" . count($res['data']) . " grupos encontrados)";
    } else {
        $error = "Erro ao buscar grupos do Node.js: " . ($res['error'] ?? 'Desconhecido');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_config'])) {
    $rawExtraAdmins = $_POST['extra_admin_jids'] ?? '';
    $parsedExtraAdmins = array_filter(array_map(function($line) {
        $clean = trim($line);
        if (!$clean) return null;
        if (!str_contains($clean, '@')) {
            $digits = preg_replace('/\D/', '', $clean);
            return $digits ? $digits . '@s.whatsapp.net' : null;
        }
        return $clean;
    }, preg_split('/[\r\n,]+/', $rawExtraAdmins)));

    $newConfig = [
        'admin_jid' => trim($_POST['admin_jid']),
        'extra_admin_jids' => array_values(array_unique($parsedExtraAdmins)),
        'daily_ranking_send_enabled' => isset($_POST['daily_ranking_send_enabled']),
        'weekly_ranking_send_enabled' => isset($_POST['weekly_ranking_send_enabled']),
        'monthly_ranking_send_enabled' => isset($_POST['monthly_ranking_send_enabled']),
        'yearly_ranking_send_enabled' => isset($_POST['yearly_ranking_send_enabled']),
        'groups' => [
            'our_classes'   => ['jid' => trim($_POST['jid_our_classes']),   'automations' => ['lembrete_aula']],
            'desafio'       => ['jid' => trim($_POST['jid_desafio']),        'automations' => ['auto_kick', 'aviso']],
            'the_lounge'    => ['jid' => trim($_POST['jid_the_lounge']),     'automations' => ['welcome', 'ranking_geral']],
            'pronunciation' => ['jid' => trim($_POST['jid_pronunciation'] ?? ''), 'automations' => ['ranking']],
            'music'         => ['jid' => trim($_POST['jid_music'] ?? ''),        'automations' => ['ranking']],
            'vocabulary'    => ['jid' => trim($_POST['jid_vocabulary'] ?? ''),   'automations' => ['ranking']],
            'games'         => ['jid' => trim($_POST['jid_games'] ?? ''),        'automations' => ['ranking']],
            'homework'      => ['jid' => trim($_POST['jid_homework'] ?? ''),     'automations' => ['ranking']],
            'protocolo_1001'=> ['jid' => trim($_POST['jid_protocolo_1001'] ?? ''),'automations' => ['ranking']]
        ],
        'templates' => [
            'welcome' => trim($_POST['tpl_welcome']),
            'classes_welcome' => trim($_POST['tpl_classes_welcome'] ?? ''),
            'birthday' => trim($_POST['tpl_birthday'] ?? ''),
            'lembrete_aula' => trim($_POST['tpl_lembrete']),
            'aviso_desafio' => trim($_POST['tpl_aviso_desafio']),
            'kick_desafio' => trim($_POST['tpl_kick_desafio']),
            'ranking_social' => trim($_POST['tpl_ranking_social'] ?? ''),
            'ranking_student' => trim($_POST['tpl_ranking_student'] ?? ''),
            'ranking_legend' => trim($_POST['tpl_ranking_legend'] ?? ''),
            'ranking_messenger' => trim($_POST['tpl_ranking_messenger'] ?? ''),
            'ranking_reactor' => trim($_POST['tpl_ranking_reactor'] ?? ''),
            'class_aviso' => trim($_POST['tpl_class_aviso'] ?? ''),
            'class_cancel' => trim($_POST['tpl_class_cancel'] ?? ''),
            'class_kickoff' => trim($_POST['tpl_class_kickoff'] ?? ''),
            'practice_aviso' => trim($_POST['tpl_practice_aviso'] ?? ''),
            'practice_cancel' => trim($_POST['tpl_practice_cancel'] ?? ''),
            'practice_kickoff' => trim($_POST['tpl_practice_kickoff'] ?? ''),
            'daily_summary_header' => trim($_POST['tpl_daily_summary_header'] ?? ''),
            'attend_confirm' => trim($_POST['tpl_attend_confirm'] ?? ''),
            'attend_late_good' => trim($_POST['tpl_attend_late_good'] ?? ''),
            'attend_late_bad' => trim($_POST['tpl_attend_late_bad'] ?? ''),
            'unattend_confirm' => trim($_POST['tpl_unattend_confirm'] ?? ''),
            'unattend_cancelled_now' => trim($_POST['tpl_unattend_cancelled_now'] ?? ''),
            'class_status' => trim($_POST['tpl_class_status'] ?? ''),
            'streak_confirm' => trim($_POST['tpl_streak_confirm'] ?? ''),
            'streak_milestone' => trim($_POST['tpl_streak_milestone'] ?? ''),
            'streak_leaderboard' => trim($_POST['tpl_streak_leaderboard'] ?? ''),
            'community_ranking_messenger' => trim($_POST['tpl_community_ranking_messenger'] ?? ''),
            'community_ranking_reactor' => trim($_POST['tpl_community_ranking_reactor'] ?? ''),
            'ranking_weekly'     => trim($_POST['tpl_ranking_weekly']     ?? ''),
            'ranking_monthly'    => trim($_POST['tpl_ranking_monthly']    ?? ''),
            'ranking_yearly'     => trim($_POST['tpl_ranking_yearly']     ?? '')
        ]
    ];
    

    
    $res = saveMentoriaConfig($newConfig, $current_lang);
    if ($res['success']) {
        // Salva settings de regras de negócio no banco (não vão pro config.json do Baileys)
        updateSetting('ltv_vitalicios', trim($_POST['ltv_vitalicios'] ?? '5000'));
        $msg = "Configurações e mensagens salvas com sucesso no servidor Baileys!";
    } else {
        $error = "Erro ao salvar no Node.js: " . ($res['error'] ?? 'Desconhecido');
    }
}

$configRes = getMentoriaConfigResult($current_lang);
$configLoaded = (bool)($configRes['success'] ?? false);
$configLoadError = $configRes['error'] ?? 'Erro desconhecido ao conectar com a API do Baileys.';
$config = $configLoaded ? ($configRes['data'] ?? []) : [];
$admin_jid = $config['admin_jid'] ?? '556192666148@s.whatsapp.net';
$extra_admin_jids = $config['extra_admin_jids'] ?? [];
$daily_ranking_send_enabled = isset($config['daily_ranking_send_enabled']) ? (bool)$config['daily_ranking_send_enabled'] : true;
$weekly_ranking_send_enabled = isset($config['weekly_ranking_send_enabled']) ? (bool)$config['weekly_ranking_send_enabled'] : true;
$monthly_ranking_send_enabled = isset($config['monthly_ranking_send_enabled']) ? (bool)$config['monthly_ranking_send_enabled'] : true;
$yearly_ranking_send_enabled = isset($config['yearly_ranking_send_enabled']) ? (bool)$config['yearly_ranking_send_enabled'] : true;
$jid_our_classes  = $config['groups']['our_classes']['jid']   ?? '';
$jid_desafio      = $config['groups']['desafio']['jid']       ?? '';
$jid_the_lounge   = $config['groups']['the_lounge']['jid']    ?? '';
$jid_pronunciation= $config['groups']['pronunciation']['jid'] ?? '';
$jid_music        = $config['groups']['music']['jid']         ?? '';
$jid_vocabulary   = $config['groups']['vocabulary']['jid']    ?? '';
$jid_games        = $config['groups']['games']['jid']         ?? '';
$jid_homework     = $config['groups']['homework']['jid']      ?? '';
$jid_protocolo_1001 = $config['groups']['protocolo_1001']['jid'] ?? '';

if ($current_lang === 'es') {
    $tpl_welcome = $config['templates']['welcome'] ?? "¡Hola, @{name}! 👋\n¡Bienvenido/a a *El Rincón*! 🎉\n¡Preséntate al grupo!";
    $tpl_classes_welcome = $config['templates']['classes_welcome'] ?? "¡Hola, @{name}! ¡Bienvenido/a a *El Aula*! 👋🎉\n\n¡Ya estás en el lugar indicado para llevar tu fluidez al siguiente nivel!\n\nTe contamos rápidamente cómo funciona la dinámica aquí:\nCada vez que hay clase, nuestro staff envía un mensaje a medianoche con el horario y las instrucciones para confirmar tu lugar. ¡Es súper sencillo!\n\nAsegúrate de leer la descripción del grupo para más detalles. ¡Estamos ansiosos por verte en la próxima sesión! Si tienes cualquier duda o necesitas ayuda, solo etiqueta al profesor. ¡Nos vemos en clase! 🌟";
    $tpl_birthday = $config['templates']['birthday'] ?? "🎂 *¡Feliz Cumpleaños, {nome}!* 🎉\n\nHoy es un día muy especial: ¡uno de nuestros increíbles miembros de la Mentoría está de cumpleaños! 🥳\n\n¡Te deseamos un nuevo año lleno de aprendizajes, alegrías y mucha fluidez! 🌟\n\n¡Deja un 🎂 o un mensaje para felicitar a {nome}! 💬 @{numero}";
    $tpl_lembrete = $config['templates']['lembrete_aula'] ?? "📚 *Recordatorio de Clase*\n¡No olvides agendar tu clase de hoy!";
    $tpl_aviso_desafio = $config['templates']['aviso_desafio'] ?? "⚠️ *¡Alerta de Desafío!*\n¡Tienes hasta la medianoche para enviar la foto de tu actividad! ⏳";
    $tpl_kick_desafio = $config['templates']['kick_desafio'] ?? "⚠️ @{name} ha sido removido/a por no cumplir con la actividad diaria.";
    $tpl_ranking_student   = $config['templates']['ranking_student'] ?? "📅 {date}\n\n⭐ *ESTUDIANTE DEL DÍA*\n\n{student_of_the_day}\n\n*Otros estudiantes:*\n{other_students}\n\n📖 *Leyenda:*\n{legend}";
    $tpl_ranking_legend    = $config['templates']['ranking_legend'] ?? "🖥️ Asistió a Clase (20 pts)\n📚 Desafío Diario (5 pts)\n👏 Compromiso con la sesión (5 pts)";
    $tpl_ranking_messenger = $config['templates']['ranking_messenger'] ?? "📅 {date}\n\n💬 *TOP MENSAJES*\n_¿Quién envió más mensajes hoy?_\n\n{top_messenger_list}";
    $tpl_ranking_reactor   = $config['templates']['ranking_reactor']   ?? "📅 {date}\n\n❤️ *TOP REACCIONES*\n_¿Quién dio más reacciones hoy?_\n\n{top_reactor_list}";

    $_sep = '━━━━━━━━━━━━━━━━━━━━━━';
    $tpl_ranking_weekly  = $config['templates']['ranking_weekly']  ?? "🗓️🗓️🗓️ *RANKING SEMANAL* 🗓️🗓️🗓️\n📅 _{period_date}_\n{sep}\n\n🌟 *ESTUDIANTE DE LA SEMANA*\n{students}\n\n{sep}\n\n💬 *MENSAJES DE LA SEMANA*\n{messages}\n\n{sep}\n\n❤️ *REACCIONES DE LA SEMANA*\n{reactions}\n\n{sep}\n\n✨ *¡Una nueva semana acaba de comenzar!*\n_Sigue practicando y destacándote._ 💪";
    $tpl_ranking_monthly = $config['templates']['ranking_monthly'] ?? "🗃️🗃️🗃️ *RANKING MENSUAL* 🗃️🗃️🗃️\n📅 _{period_date}_\n{sep}\n\n🌟 *ESTUDIANTE DEL MES*\n{students}\n\n{sep}\n\n💬 *MENSAJES DEL MES*\n{messages}\n\n{sep}\n\n❤️ *REACCIONES DEL MES*\n{reactions}\n\n{sep}\n\n🌙 *¡Comienza un nuevo mes!*\n_¡Vamos por más!_ 🏆";
    $tpl_ranking_yearly  = $config['templates']['ranking_yearly']  ?? "🏅🏅🏅 *RANKING ANUAL* 🏅🏅🏅\n📅 _{period_date}_\n{sep}\n\n🌟 *ESTUDIANTE DEL AÑO*\n{students}\n\n{sep}\n\n💬 *MENSAJES DEL AÑO*\n{messages}\n\n{sep}\n\n❤️ *REACCIONES DEL AÑO*\n{reactions}\n\n{sep}\n\n🌅 *¡Feliz Año Nuevo! 🎉*";
    $tpl_class_aviso = $config['templates']['class_aviso'] ?? "👨‍🏫 *Clase con el Profesor — {date}*\n\nTenemos una clase programada para las *{horario}*.\nSi deseas participar, responde con `!attend`.\n\n⏳ Plazo para confirmar: *{deadline}*.";
    $tpl_class_cancel = $config['templates']['class_cancel'] ?? "❌ *Clase Cancelada*\n\nLamentablemente, no tuvimos confirmaciones para la clase de las {horario}. ¡Nos vemos en la próxima! 👋";
    $tpl_class_kickoff = $config['templates']['class_kickoff'] ?? "👨‍🏫 *¡La clase comienza AHORA!*\n\nIngresa a la sala aquí: {link}\n\n¡Buena sesión! 💪";

    $tpl_practice_aviso = $config['templates']['practice_aviso'] ?? "🗣️ *Práctica entre Estudiantes — {date}*\n\nUna sesión de conversación está programada para las *{horario}*.\n_Sin profesor: ¡ustedes practicando juntos!_\n\nPara unirte, responde con `!attend`.\n\n⏳ Plazo: *{deadline}*. _(Mínimo 2 estudiantes)_";
    $tpl_practice_cancel = $config['templates']['practice_cancel'] ?? "❌ *Sesión Cancelada*\n\nNo alcanzamos el mínimo de 2 estudiantes para la práctica de las {horario}. ¡Hasta la próxima! 👋";
    $tpl_practice_kickoff = $config['templates']['practice_kickoff'] ?? "🗣️ *¡La práctica comienza AHORA!*\n\nEnlace: {link}\n\n¡Buena conversación! 🚀";

    $tpl_daily_summary_header = $config['templates']['daily_summary_header'] ?? "✅ ¡Asistencia confirmada para @{name}!\n\n📅 *Horario de hoy — {date}*\n{sessionsBlock}";
    $tpl_attend_confirm = $tpl_daily_summary_header;
    $tpl_attend_late_good = $config['templates']['attend_late_good'] ?? "⏰ El plazo para confirmar ya pasó, @{name}.\n\n✅ *Buenas noticias:* ¡La clase está confirmada y se realizará!{listText}";
    $tpl_attend_late_bad = $config['templates']['attend_late_bad'] ?? "⏰ El plazo para confirmar ya pasó, @{name}.\n\n❌ *Malas noticias:* La clase ya había sido cancelada por falta de confirmaciones.";
    $tpl_unattend_confirm = $config['templates']['unattend_confirm'] ?? "🗑️ Inscripción cancelada para @{name}.{listText}";
    $tpl_unattend_cancelled_now = $config['templates']['unattend_cancelled_now'] ?? "🚨 *CLASE CANCELADA*\n\nComo ya no quedan alumnos confirmados, la clase de hoy ha sido cancelada.";
    $tpl_class_status = $config['templates']['class_status'] ?? "📋 *Estado de la Clase — {class_info}*\n\n*Confirmados:*\n{attendees}\n\nPlazo para confirmar: {deadline_info}";
    $tpl_streak_confirm = $config['templates']['streak_confirm'] ?? "✅ ¡Imagen registrada, @{name}! ¡Tienes una racha de {streak} días seguidos! 🔥";
    $tpl_streak_milestone = $config['templates']['streak_milestone'] ?? "🎉 ¡FELICITACIONES! @{name} acaba de alcanzar {streak} días seguidos de racha! 🏆";
    $tpl_streak_leaderboard = $config['templates']['streak_leaderboard'] ?? "🏆 *Récords Históricos de Racha*\n\n{allTimeList}\n🔥 *Rachas Activas Hoy*\n\n{activeList}";
} else {
    $tpl_welcome = $config['templates']['welcome'] ?? "Hey, @{name}! 👋\nWelcome to *The Lounge*! 🎉\nIntroduce yourself to the group!";
    $tpl_classes_welcome = $config['templates']['classes_welcome'] ?? "Hey @{name}, welcome to *Our Classes*! 👋🎉\n\nYou are officially in the right place to level up your speaking!\n\nA quick heads-up on how things work here:\nWhenever there is a class, our staff sends a message right at midnight with the class time and instructions on how to confirm your spot. It's super simple!\n\nMake sure to read the group description for more details. We can’t wait to see you at the next session! Whenever you need help, just tag the teacher. See you in class! 🌟";
    $tpl_birthday = $config['templates']['birthday'] ?? "🎂 *Happy Birthday, {nome}!* 🎉\n\nToday is a special day — one of our amazing Mentorship members is celebrating their birthday! 🥳\n\nWe hope this new year of life brings you lots of growth, joy, and of course... fluency! 🌟\n\nDrop a 🎂 or send a birthday message to make {nome}'s day even more special! 💬 @{numero}";
    $tpl_lembrete = $config['templates']['lembrete_aula'] ?? "📚 *Daily Class Reminder*\nDon't forget to book today's class on Calendly!";
    $tpl_aviso_desafio = $config['templates']['aviso_desafio'] ?? "⚠️ *Challenge Alert!*\nYou have until midnight to post your activity!";
    $tpl_kick_desafio = $config['templates']['kick_desafio'] ?? "⚠️ @{name} has been removed for missing the daily activity.";
    $tpl_ranking_student   = $config['templates']['ranking_student'] ?? "📅 {date}\n\n⭐ *STUDENT OF THE DAY*\n\n{student_of_the_day}\n\n*Other students:*\n{other_students}\n\n📖 *Legend:*\n{legend}";
    $tpl_ranking_legend    = $config['templates']['ranking_legend'] ?? "🖥️ Attended Class (20 pts)\n🗣️ Reading out loud (5 pts)\n📚 Challenge (5 pts)\n🎶 Music Lab (4 pts)\n🧩 Games (2 pts)\n👏 Session commitment (5 pts)\n📒 New word! (1 pt)";
    $tpl_ranking_messenger = $config['templates']['ranking_messenger'] ?? "📅 {date}\n\n💬 *TOP MESSENGER*\n_Who sent the most messages today?_\n\n{top_messenger_list}";
    $tpl_ranking_reactor   = $config['templates']['ranking_reactor']   ?? "📅 {date}\n\n❤️ *TOP REACTOR*\n_Who gave the most reactions today?_\n\n{top_reactor_list}";

    $_sep = '━━━━━━━━━━━━━━━━━━━━━━';
    $tpl_ranking_weekly  = $config['templates']['ranking_weekly']  ?? "🗓️🗓️🗓️ *RANKING SEMANAL* 🗓️🗓️🗓️\n📅 _{period_date}_\n{sep}\n\n🌟 *STUDENT OF THE WEEK*\n{students}\n\n{sep}\n\n💬 *WORD SLINGERS DA SEMANA*\n_Who sent the most messages?_\n{messages}\n\n{sep}\n\n❤️ *EMOJI GANG DA SEMANA*\n_Who gave the most reactions?_\n{reactions}\n\n{sep}\n\n✨ *A new week has just begun!*\n_Keep showing up, keep practicing, keep standing out. Next week's podium is still up for grabs — will it be yours?_ 💪";
    $tpl_ranking_monthly = $config['templates']['ranking_monthly'] ?? "🗃️🗃️🗃️ *RANKING MENSAL* 🗃️🗃️🗃️\n📅 _{period_date}_\n{sep}\n\n🌟 *STUDENT OF THE MONTH*\n{students}\n\n{sep}\n\n💬 *WORD SLINGERS DO MÊS*\n_Who sent the most messages?_\n{messages}\n\n{sep}\n\n❤️ *EMOJI GANG DO MÊS*\n_Who gave the most reactions?_\n{reactions}\n\n{sep}\n\n🌙 *A new month begins!*\n_Can you beat your score from last month? Push yourself a little further — every message, every reaction, every class gets you closer to the top. Go for it!_ 🏆";
    $tpl_ranking_yearly  = $config['templates']['ranking_yearly']  ?? "🏅🏅🏅 *RANKING ANUAL* 🏅🏅🏅\n📅 _{period_date}_\n{sep}\n\n🌟 *STUDENT OF THE YEAR*\n{students}\n\n{sep}\n\n💬 *WORD SLINGERS DO ANO*\n_Who sent the most messages?_\n{messages}\n\n{sep}\n\n❤️ *EMOJI GANG DO ANO*\n_Who gave the most reactions?_\n{reactions}\n\n{sep}\n\n🌅 *The year has turned. The journey continues.*\n_The English you learn, nobody can take from you. In this new year, may every new word be one more step towards your growth — and greater fluency for those who are already there. Happy New Year! 🎉_";
    $tpl_class_aviso = $config['templates']['class_aviso'] ?? "👨‍🏫 *Teacher Class — {date}*\n\nWe have a class with the teacher scheduled for *{horario}*.\nIf you want to participate, please reply with `!attend`.\n\n⏳ Deadline to confirm: *{deadline}*.";
    $tpl_class_cancel = $config['templates']['class_cancel'] ?? "❌ *Class Cancelled*\n\nUnfortunately, we didn't get any confirmations for the {horario} class today. See you next time! 👋";
    $tpl_class_kickoff = $config['templates']['class_kickoff'] ?? "👨‍🏫 *Teacher Class is starting NOW!*\n\nJoin the room here: {link}\n\nHave a great session! 💪";

    $tpl_practice_aviso = $config['templates']['practice_aviso'] ?? "🗣️ *Students Practice — {date}*\n\nA students-only conversation session is scheduled for *{horario}*.\n_No teacher — just you practicing together!_\n\nIf you want to join, reply with `!attend`.\n\n⏳ Deadline to confirm: *{deadline}*. _(Minimum 2 students required)_";
    $tpl_practice_cancel = $config['templates']['practice_cancel'] ?? "❌ *Practice Session Cancelled*\n\nUnfortunately, we didn't reach the minimum of 2 students for the {horario} practice session today. See you next time! 👋";
    $tpl_practice_kickoff = $config['templates']['practice_kickoff'] ?? "🗣️ *Practice Session is starting NOW!*\n\nJoin the room here: {link}\n\nHave a great conversation! 🚀";

    $tpl_daily_summary_header = $config['templates']['daily_summary_header'] ?? "✅ Attendance confirmed for @{name}!\n\n📅 *Today’s Schedule — {date}*\n{sessionsBlock}";

    $tpl_attend_confirm = $tpl_daily_summary_header;
    $tpl_attend_late_good = $config['templates']['attend_late_good'] ?? "⏰ The deadline to confirm attendance has passed, @{name}.\n\n✅ *Good news:* The class is confirmed and will happen anyway!{listText}";
    $tpl_attend_late_bad = $config['templates']['attend_late_bad'] ?? "⏰ The deadline to confirm attendance has passed, @{name}.\n\n❌ *Bad news:* The class was already cancelled due to lack of attendees.";
    $tpl_unattend_confirm = $config['templates']['unattend_confirm'] ?? "🗑️ Registration cancelled for @{name}.{listText}";
    $tpl_unattend_cancelled_now = $config['templates']['unattend_cancelled_now'] ?? "🚨 *CLASS CANCELLED*\n\nSince there are no more students confirmed, today's class is now cancelled.";
    $tpl_class_status = $config['templates']['class_status'] ?? "📋 *Class Status — {class_info}*\n\n*Confirmed Attendees:*\n{attendees}\n\nDeadline to confirm: {deadline_info}";
    $tpl_streak_confirm = $config['templates']['streak_confirm'] ?? "✅ Image computed, @{name}! You are on a {streak}-day streak! 🔥";
    $tpl_streak_milestone = $config['templates']['streak_milestone'] ?? "🎉 CONGRATULATIONS! @{name} just hit a {streak}-day streak! Legend! 🏆";
    $tpl_streak_leaderboard = $config['templates']['streak_leaderboard'] ?? "🏆 *All-Time Streak Records*\n\n{allTimeList}\n🔥 *Active Streaks Today*\n\n{activeList}";
}

$cache_file = __DIR__ . '/groups_cache.json';
$available_groups = [];
if (file_exists($cache_file)) {
    $res1 = file_get_contents($cache_file);
    $res1 = preg_replace('/^[\xef\xbb\xbf]+/', '', $res1);
    $dec1 = json_decode($res1, true);
    if (is_array($dec1) && !empty($dec1)) {
        $available_groups = $dec1;
        usort($available_groups, function($a, $b) {
            return strcasecmp($a['subject'] ?? '', $b['subject'] ?? '');
        });
    }
}

// Fallback: se o cache estiver vazio ou não existir, busca diretamente da API
if (empty($available_groups)) {
    $res = sendBaileysRequest('/groups', null, 'GET');
    if ($res['success'] && is_array($res['data']) && !empty($res['data'])) {
        $available_groups = $res['data'];
        usort($available_groups, function($a, $b) {
            return strcasecmp($a['subject'] ?? '', $b['subject'] ?? '');
        });
        file_put_contents($cache_file, json_encode($res['data'], JSON_UNESCAPED_UNICODE));
    }
}
function renderGroupSelect($name, $currentValue, $groups) {
    $html = '<select name="' . $name . '" class="select2-groups" style="width: 100%;">';
    $html .= '<option value="">Selecione um grupo...</option>';
    $found = false;
    foreach ($groups as $g) {
        $id = htmlspecialchars($g['id']);
        $rawSubj = $g['subject'] ?? 'Sem Nome';
        $subj = htmlspecialchars($rawSubj);
        
        // Transforma caracteres unicode matemáticos/estilizados em letras normais no backend
        $cleanSubj = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', Normalizer::normalize($rawSubj, Normalizer::FORM_KD));
        if ($cleanSubj) {
            // Remove qualquer caractere que não pôde ser convertido para ASCII (como emojis que viraram ?)
            $cleanSubj = trim(preg_replace('/[?]/', '', $cleanSubj));
        }
        if (!$cleanSubj) $cleanSubj = $rawSubj;
        $cleanSubj = htmlspecialchars($cleanSubj);

        $label = ($cleanSubj !== $rawSubj && !empty(trim($cleanSubj))) ? "$subj ($cleanSubj)  |  $id" : "$subj  |  $id";

        $sel = (trim(strtolower($id)) === trim(strtolower($currentValue))) ? 'selected' : '';
        if ($sel) $found = true;
        $html .= "<option value=\"$id\" data-clean=\"$cleanSubj\" $sel>$label</option>";
    }
    if ($currentValue && !$found) {
        $val = htmlspecialchars($currentValue);
        $html .= "<option value=\"$val\" selected>$val (Personalizado)</option>";
    }
    $html .= '</select>';
    return $html;
}

// --- LOGIC: AGENDA ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_schedule'])) {
    $action = $_POST['action_schedule'];
    if ($action === 'add' || $action === 'edit') {
        $day_of_week = (int)$_POST['day_of_week'];
        $start_time = $_POST['start_time'];
        $meet_link = trim($_POST['meet_link']);
        $session_type = $_POST['session_type'] ?? 'teacher_class';
        $group_jid = $config['groups']['our_classes']['jid'] ?? '';
        
        if (empty($group_jid)) {
            $error = "Por favor, configure primeiro o grupo Our Classes na aba de Mensagens.";
        } else {
            if ($action === 'add') {
                $stmt = $conn->prepare("INSERT INTO class_schedule (group_jid, day_of_week, start_time, meet_link, session_type, lang_id) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$group_jid, $day_of_week, $start_time, $meet_link, $session_type, $current_lang]);
                $msg = "Horário adicionado com sucesso!";
            } else {
                $id = (int)$_POST['id'];
                $stmt = $conn->prepare("UPDATE class_schedule SET day_of_week=?, start_time=?, meet_link=?, session_type=?, lang_id=? WHERE id=?");
                $stmt->execute([$day_of_week, $start_time, $meet_link, $session_type, $current_lang, $id]);
                $msg = "Horário atualizado com sucesso!";
            }
        }
    } elseif ($action === 'toggle') {
        $id = (int)$_POST['id'];
        $status = (int)$_POST['status'];
        $stmt = $conn->prepare("UPDATE class_schedule SET is_active=? WHERE id=?");
        $stmt->execute([$status, $id]);
        $msg = "Status do horário atualizado.";
    } elseif ($action === 'delete') {
        $id = (int)$_POST['id'];
        $stmt = $conn->prepare("DELETE FROM class_schedule WHERE id=?");
        $stmt->execute([$id]);
        $msg = "Horário removido com sucesso.";
    }
}

// --- LOGIC: PILULAS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_pilula']) && $_POST['action_pilula'] === 'save') {
    $pilula_id = (int)$_POST['pilula_id'];
    $titulo = trim($_POST['titulo']);
    $texto_corpo = trim($_POST['texto_corpo']);
    $enquete_pergunta = trim($_POST['enquete_pergunta']);
    
    $enquete_opcoes_raw = trim($_POST['enquete_opcoes']);
    $enquete_opcoes_json = null;
    if (!empty($enquete_opcoes_raw)) {
        $opcoes = array_map('trim', explode(',', $enquete_opcoes_raw));
        $opcoes = array_filter($opcoes);
        if (!empty($opcoes)) {
            $enquete_opcoes_json = json_encode(array_values($opcoes), JSON_UNESCAPED_UNICODE);
        }
    }
    
    $ativo = isset($_POST['ativo']) && $_POST['ativo'] == '1' ? 1 : 0;
    
    $stmt = $conn->prepare("UPDATE pilulas_conteudo SET titulo=?, texto_corpo=?, enquete_pergunta=?, enquete_opcoes=?, ativo=? WHERE id=?");
    $stmt->execute([$titulo, $texto_corpo, $enquete_pergunta, $enquete_opcoes_json, $ativo, $pilula_id]);
    
    $msg = "Pílula salva com sucesso!";
}

// --- LOGIC: E-BOOK ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_ebook']) && $_POST['action_ebook'] === 'save') {
    $ebook_id    = (int)$_POST['ebook_id'];
    $titulo      = trim($_POST['titulo']);
    $descricao   = trim($_POST['descricao'] ?? '');
    $ativo       = isset($_POST['ativo']) && $_POST['ativo'] == '1' ? 1 : 0;

    try {
        $stmtEbookSave = $conn->prepare("UPDATE ebook_palavras SET titulo=?, descricao=?, ativo=? WHERE id=?");
        $stmtEbookSave->execute([$titulo, $descricao, $ativo, $ebook_id]);
        $msg = "Palavra #" . (int)($_POST['ebook_numero'] ?? 0) . " atualizada com sucesso!";
    } catch (Exception $e) {
        $error = "Erro ao salvar palavra do e-book: " . $e->getMessage();
    }
}

$schedules = [];
try {
    $stmtSched = $conn->prepare("SELECT * FROM class_schedule WHERE lang_id = ? ORDER BY day_of_week ASC, start_time ASC");
    $stmtSched->execute([$current_lang]);
    $schedules = $stmtSched->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {} // Fail gracefully se a tabela não existir
$days = [1 => 'Segunda-feira', 2 => 'Terça-feira', 3 => 'Quarta-feira', 4 => 'Quinta-feira', 5 => 'Sexta-feira', 6 => 'Sábado', 7 => 'Domingo'];

// Carrega logs de diagnóstico do cron de quórum (tabela criada automaticamente pelo cron)
$cronDiagLogs = [];
try {
    $cronDiagLogs = $conn->query("SELECT * FROM mentoria_cron_execucoes ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {} // Tabela ainda não existe se o cron nunca rodou

if (isset($_GET['msg'])) $msg = $_GET['msg'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Hub da Mentoria | Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <style>
        /* Base styles */
        :root {
            --primary-bg: #0f172a;
            --sidebar-bg: #1e293b;
            --accent-red: #e31d1c;
            --accent-blue: #38bdf8;
            --text-main: #f1f5f9;
            --text-dim: #94a3b8;
            --white: #ffffff;
            --card-bg: #1e293b;
            --input-bg: #0f172a;
            --success: #10b981;
            --warning: #f59e0b;
            --danger: #ef4444;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; }
        body { background: var(--primary-bg); color: var(--text-main); display: flex; min-height: 100vh; }
        .main-content { flex: 1; padding: 40px; overflow-y: auto; }
        .alert { padding: 15px; background: rgba(16, 185, 129, 0.1); color: var(--success); border-radius: 12px; margin-bottom: 20px; border: 1px solid rgba(16, 185, 129, 0.2); }
        .alert.error { background: rgba(227, 29, 28, 0.1); color: var(--accent-red); border-color: rgba(227, 29, 28, 0.2); }

        /* Main Tabs */
        .main-tabs-nav { display: flex; gap: 15px; margin-bottom: 30px; border-bottom: 2px solid rgba(255,255,255,0.05); flex-wrap: wrap; }
        .main-tab-btn { padding: 15px 30px; border: none; background: transparent; color: var(--text-dim); font-size: 1.1rem; font-weight: 600; cursor: pointer; position: relative; transition: 0.3s; white-space: nowrap; }
        .main-tab-btn:hover { color: var(--white); }
        .main-tab-btn.active { color: var(--accent-red); }
        .main-tab-btn.active::after { content: ''; position: absolute; bottom: -2px; left: 0; width: 100%; height: 2px; background: var(--accent-red); }
        
        .main-tab-content { display: none; }
        .main-tab-content.active { display: block; animation: fadeIn 0.3s; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }

        /* Select2 override */
        .select2-container--default .select2-selection--single { background-color: var(--input-bg); border: 1px solid rgba(255,255,255,0.15); border-radius: 8px; height: 46px; }
        .select2-container--default .select2-selection--single .select2-selection__rendered { color: var(--text-main); line-height: 46px; padding-left: 14px; }
        .select2-dropdown { background-color: #1e293b; border: 1px solid rgba(255,255,255,0.15); border-radius: 8px; color: var(--text-main); z-index: 99999; }
        .select2-search--dropdown .select2-search__field { background-color: var(--input-bg); color: var(--text-main); border: 1px solid rgba(255,255,255,0.2); }
        .select2-results__option { padding: 10px 14px; color: var(--text-main); font-size: 0.88rem; }
        .select2-container--default .select2-results__option--highlighted.select2-results__option--selectable { background-color: var(--accent-red) !important; color: white !important; }
        .select2-container--default .select2-results__option[aria-selected="true"] { background-color: rgba(255,255,255,0.1) !important; color: var(--text-main) !important; }
    </style>
</head>
<body>
    <?php include __DIR__ . '/includes/sidebar.php'; ?>

    <main class="main-content">
        <div style="margin-bottom: 25px; display: flex; justify-content: space-between; align-items: flex-end; flex-wrap: wrap; gap: 20px;">
            <div>
                <h1 style="font-size: 2.2rem; font-weight: 700; color: var(--white);">Hub da Mentoria</h1>
                <p style="color: var(--text-dim); font-size: 1.05rem;">Gestão centralizada de alunos, pagamentos, automações e agenda de aulas.</p>
            </div>
            <!-- Seletor de Idioma da Mentoria -->
            <?php
            // Mapeia lang_id para código de bandeira do country-flag-icons
            $flagMap = [
                'en' => 'US',
                'es' => 'ES',
                'fr' => 'FR',
                'de' => 'DE',
                'it' => 'IT',
                'pt' => 'BR',
            ];
            ?>
            <div style="background: var(--sidebar-bg); padding: 6px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.08); display: flex; gap: 6px; align-items: center;">
                <span style="font-size: 0.8rem; color: var(--text-dim); text-transform: uppercase; font-weight: 700; letter-spacing: 0.5px; padding: 0 10px;">Mentoria:</span>
                <?php foreach ($available_langs as $l):
                    $isActive = ($current_lang === $l['lang_id']);
                    $flagCode = $flagMap[$l['lang_id']] ?? strtoupper($l['lang_id']);
                    $flagSrc  = 'https://flagcdn.com/w40/' . strtolower($flagCode) . '.png';
                ?>
                    <a href="mentoria.php?lang=<?= urlencode($l['lang_id']) ?>&tab=<?= urlencode($active_tab) ?>"
                       style="display: flex; align-items: center; gap: 8px; padding: 8px 16px; border-radius: 8px; font-weight: 600; font-size: 0.92rem; text-decoration: none; transition: all 0.2s; <?= $isActive ? 'background: var(--accent-red); color: white; box-shadow: 0 4px 12px rgba(227,29,28,0.3);' : 'color: var(--text-dim); background: transparent;' ?>">
                        <img src="<?= $flagSrc ?>" alt="<?= htmlspecialchars($flagCode) ?>"
                             style="width: 22px; height: 15px; border-radius: 3px; object-fit: cover; box-shadow: 0 1px 4px rgba(0,0,0,0.4); flex-shrink: 0;">
                        <span><?= htmlspecialchars($l['nome']) ?></span>
                    </a>
                <?php endforeach; ?>
                <?php if (!empty($all_langs)): ?>
                <button type="button" onclick="document.getElementById('modalGerenciarMentorias').style.display='flex'"
                        title="Ativar / Desativar Mentorias"
                        style="background: rgba(255,255,255,0.06); color: var(--text-dim); border: 1px solid rgba(255,255,255,0.1); padding: 8px 12px; border-radius: 8px; cursor: pointer; font-size: 0.85rem; display: flex; align-items: center; gap: 6px;">
                    <i class="fas fa-power-off"></i>
                </button>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($all_langs)): ?>
        <div id="modalGerenciarMentorias" style="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.7); z-index: 9999; align-items: center; justify-content: center;">
            <div style="background: var(--sidebar-bg); border: 1px solid rgba(255,255,255,0.12); border-radius: 14px; padding: 24px; width: 100%; max-width: 420px; box-shadow: 0 20px 50px rgba(0,0,0,0.5);">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
                    <h3 style="margin: 0; font-size: 1.1rem; color: #fff;"><i class="fas fa-power-off" style="color: var(--accent-red); margin-right: 8px;"></i>Status das Mentorias</h3>
                    <button type="button" onclick="document.getElementById('modalGerenciarMentorias').style.display='none'" style="background: none; border: none; color: var(--text-dim); font-size: 1.2rem; cursor: pointer;">&times;</button>
                </div>
                <p style="font-size: 0.85rem; color: var(--text-dim); margin-bottom: 16px;">Desativar uma mentoria oculta ela do painel e impede que os crons e o bot processem disparos para ela, mantendo todos os dados salvos.</p>
                <div style="display: flex; flex-direction: column; gap: 10px;">
                    <?php foreach ($all_langs as $ml):
                        $mlAtivo = (int)$ml['ativo'] === 1;
                    ?>
                    <form method="POST" style="display: flex; justify-content: space-between; align-items: center; background: rgba(15,23,42,0.6); padding: 14px 16px; border-radius: 10px; border: 1px solid rgba(255,255,255,0.06);">
                        <input type="hidden" name="toggle_mentoria_lang" value="1">
                        <input type="hidden" name="toggle_lang_id" value="<?= htmlspecialchars($ml['lang_id']) ?>">
                        <input type="hidden" name="new_ativo" value="<?= $mlAtivo ? '0' : '1' ?>">
                        <div style="display: flex; flex-direction: column; gap: 2px;">
                            <span style="font-weight: 600; color: #fff; font-size: 0.98rem;"><?= htmlspecialchars($ml['nome']) ?></span>
                            <span style="font-size: 0.78rem; color: <?= $mlAtivo ? '#4ade80' : '#94a3b8' ?>;">
                                <?= $mlAtivo ? '● Ativa (rodando normalmente)' : '○ Desativada (pausada)' ?>
                            </span>
                        </div>
                        <button type="submit"
                                onclick="return confirm('Tem certeza que deseja <?= $mlAtivo ? 'DESATIVAR' : 'ATIVAR' ?> a mentoria <?= htmlspecialchars($ml['nome']) ?>?')"
                                title="<?= $mlAtivo ? 'Clique para desativar' : 'Clique para ativar' ?>"
                                style="position: relative; width: 48px; height: 26px; border-radius: 999px; border: none; cursor: pointer; transition: background 0.2s; padding: 0; background: <?= $mlAtivo ? '#22c55e' : '#334155' ?>; flex-shrink: 0;">
                            <span style="position: absolute; top: 3px; left: <?= $mlAtivo ? '25px' : '3px' ?>; width: 20px; height: 20px; border-radius: 50%; background: #fff; box-shadow: 0 1px 4px rgba(0,0,0,0.35); transition: left 0.2s;"></span>
                        </button>
                    </form>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($msg): ?><div class="alert"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($msg) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert error"><i class="fas fa-exclamation-triangle"></i> <?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php
        // ⚠️ AVISO CRÍTICO: diferenciar falha de conexão com a API vs. grupos realmente não configurados
        if (!$configLoaded): ?>
        <div style="background: rgba(245,158,11,0.15); border: 1px solid rgba(245,158,11,0.5); border-radius: 12px; padding: 18px 22px; margin-bottom: 24px; display: flex; align-items: flex-start; gap: 14px;">
            <i class="fas fa-plug" style="color: #f59e0b; font-size: 1.4rem; margin-top: 2px; flex-shrink: 0;"></i>
            <div>
                <strong style="color: #f59e0b; font-size: 1.05rem;">⚠️ Não foi possível carregar as configurações do bot Baileys</strong>
                <p style="color: #fde68a; margin-top: 6px; font-size: 0.93rem;">
                    A API do bot não respondeu (<?= htmlspecialchars($configLoadError) ?>).
                    Isso <strong>não significa</strong> que os grupos foram apagados — o bot pode continuar funcionando normalmente.
                    Evite clicar em <strong>Salvar Configurações</strong> até que a conexão seja restabelecida para não sobrescrever os dados com campos vazios.
                </p>
                <button onclick="window.location.reload()" style="margin-top: 10px; background: #f59e0b; color: #0f172a; border: none; padding: 8px 18px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 0.9rem;">
                    <i class="fas fa-sync-alt"></i> Tentar novamente
                </button>
            </div>
        </div>
        <?php else:
        $groupsConfigured = array_filter([
            $jid_the_lounge, $jid_desafio, $jid_our_classes,
            $jid_pronunciation, $jid_music, $jid_vocabulary, $jid_games, $jid_protocolo_1001
        ], fn($v) => !empty(trim($v ?? '')));
        if (count($groupsConfigured) === 0): ?>
        <div style="background: rgba(239,68,68,0.15); border: 1px solid rgba(239,68,68,0.5); border-radius: 12px; padding: 18px 22px; margin-bottom: 24px; display: flex; align-items: flex-start; gap: 14px;">
            <i class="fas fa-exclamation-triangle" style="color: #ef4444; font-size: 1.4rem; margin-top: 2px; flex-shrink: 0;"></i>
            <div>
                <strong style="color: #ef4444; font-size: 1.05rem;">⚠️ Nenhum grupo configurado — o bot está IGNORANDO todas as mensagens!</strong>
                <p style="color: #fca5a5; margin-top: 6px; font-size: 0.93rem;">
                    O bot precisa saber quais grupos monitorar para contabilizar mensagens, imagens e reações.
                    Acesse a aba <strong>Mensagens e Grupos</strong>, selecione os grupos nos campos abaixo e clique em <strong>Salvar Configurações</strong>.
                </p>
                <button onclick="document.querySelector('[onclick=\"switchMainTab(\'mensagens\')\"]').click()" style="margin-top: 10px; background: #ef4444; color: white; border: none; padding: 8px 18px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 0.9rem;">
                    <i class="fas fa-arrow-right"></i> Ir para Mensagens e Grupos
                </button>
            </div>
        </div>
        <?php endif; endif; ?>

        <div class="main-tabs-nav">
            <button class="main-tab-btn <?= $active_tab == 'pagamentos' ? 'active' : '' ?>" onclick="switchMainTab('pagamentos')"><i class="fas fa-users"></i> Alunos</button>
            <button class="main-tab-btn <?= $active_tab == 'cobrancas' ? 'active' : '' ?>" onclick="switchMainTab('cobrancas')"><i class="fas fa-money-bill-wave"></i> Mensalidades</button>
            <button class="main-tab-btn <?= $active_tab == 'mensagens' ? 'active' : '' ?>" onclick="switchMainTab('mensagens')"><i class="fas fa-robot"></i> Mensagens e Grupos</button>
            <button class="main-tab-btn <?= $active_tab == 'agenda' ? 'active' : '' ?>" onclick="switchMainTab('agenda')"><i class="fas fa-calendar-alt"></i> Agenda Classes</button>
            <button class="main-tab-btn <?= $active_tab == 'streaks' ? 'active' : '' ?>" onclick="switchMainTab('streaks')"><i class="fas fa-fire"></i> Streaks Desafio</button>
            <button class="main-tab-btn <?= $active_tab == 'score_editor' ? 'active' : '' ?>" onclick="switchMainTab('score_editor')"><i class="fas fa-trophy"></i> Ranking</button>
            <button class="main-tab-btn <?= $active_tab == 'odysee' ? 'active' : '' ?>" onclick="switchMainTab('odysee')"><i class="fas fa-video"></i> Odysee</button>
            <button class="main-tab-btn <?= $active_tab == 'telegram_cobranca' ? 'active' : '' ?>" onclick="switchMainTab('telegram_cobranca')"><i class="fab fa-telegram"></i> Avisos Telegram</button>
            <button class="main-tab-btn <?= $active_tab == 'pilulas' ? 'active' : '' ?>" onclick="switchMainTab('pilulas')"><i class="fas fa-pills"></i> Pílulas de Inglês</button>
            <button class="main-tab-btn <?= $active_tab == 'ebook' ? 'active' : '' ?>" onclick="switchMainTab('ebook')"><i class="fas fa-book-open"></i> E-book</button>
        </div>

        <div id="tab_pagamentos" class="main-tab-content <?= $active_tab == 'pagamentos' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_pagamentos.php'; ?>
        </div>

        <div id="tab_cobrancas" class="main-tab-content <?= $active_tab == 'cobrancas' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_cobrancas.php'; ?>
        </div>

        <div id="tab_mensagens" class="main-tab-content <?= $active_tab == 'mensagens' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_mensagens.php'; ?>
        </div>

        <div id="tab_agenda" class="main-tab-content <?= $active_tab == 'agenda' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_agenda.php'; ?>
        </div>

        <div id="tab_streaks" class="main-tab-content <?= $active_tab == 'streaks' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_streaks.php'; ?>
        </div>

        <div id="tab_score_editor" class="main-tab-content <?= $active_tab == 'score_editor' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_score_editor.php'; ?>
        </div>

        <div id="tab_odysee" class="main-tab-content <?= $active_tab == 'odysee' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_odysee.php'; ?>
        </div>

        <div id="tab_telegram_cobranca" class="main-tab-content <?= $active_tab == 'telegram_cobranca' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_telegram_cobranca.php'; ?>
        </div>

        <div id="tab_pilulas" class="main-tab-content <?= $active_tab == 'pilulas' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_pilulas.php'; ?>
        </div>

        <div id="tab_ebook" class="main-tab-content <?= $active_tab == 'ebook' ? 'active' : '' ?>">
            <?php include 'mentoria_tabs/tab_ebook.php'; ?>
        </div>

    </main>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script>
        function switchMainTab(tabId) {
            document.querySelectorAll('.main-tab-content').forEach(el => el.classList.remove('active'));
            document.querySelectorAll('.main-tab-btn').forEach(el => el.classList.remove('active'));
            document.getElementById('tab_' + tabId).classList.add('active');
            event.currentTarget.classList.add('active');

            // Update URL query without reloading so refresh keeps state
            const url = new URL(window.location);
            url.searchParams.set('tab', tabId);
            window.history.replaceState({}, '', url);

            // Re-sincroniza largura do Select2 caso tenha sido aberto dentro de aba oculta
            $('.select2-groups').each(function() {
                if ($(this).data('select2')) {
                    $(this).select2('destroy');
                }
            });
            initSelect2Groups();
        }

        // Função universal para desconstruir fontes estilizadas do WhatsApp (Unicode Math Bold/Italic/Sans) e acentos
        function normalizeSearchText(text) {
            if (!text) return '';
            return text
                .normalize('NFKD') // Normaliza caracteres Unicode matemáticos e compatibilidade (ex: 𝗘𝗹 -> El, 𝗿𝗶𝗻𝗰𝗼𝗻 -> rincon)
                .replace(/[\u0300-\u036f]/g, '') // Remove acentos
                .toLowerCase()
                .trim();
        }

        function initSelect2Groups() {
            $('.select2-groups').select2({
                placeholder: "Busque pelo nome do grupo ou JID...",
                allowClear: true,
                dropdownParent: $(document.body),
                width: '100%',
                matcher: function(params, data) {
                    // Se não tiver termo digitado, retorna todos
                    if ($.trim(params.term) === '') {
                        return data;
                    }

                    // Se não tiver texto ou id na opção, ignora
                    if (typeof data.text === 'undefined') {
                        return null;
                    }

                    const termNorm = normalizeSearchText(params.term);
                    const textNorm = normalizeSearchText(data.text);
                    const idNorm   = normalizeSearchText(data.id || '');
                    const cleanNorm = normalizeSearchText($(data.element).data('clean') || '');

                    // Compara termo normalizado contra o texto normalizado, data-clean e JID
                    if (textNorm.indexOf(termNorm) > -1 || cleanNorm.indexOf(termNorm) > -1 || idNorm.indexOf(termNorm) > -1) {
                        return data;
                    }

                    return null;
                },
                language: { noResults: function() { return "Nenhum grupo encontrado"; } }
            });
        }

        $(document).ready(function() {
            initSelect2Groups();

            $(document).on('select2:open', function() {
                setTimeout(function() {
                    const field = document.querySelector('.select2-container--open .select2-search__field');
                    if (field) field.focus();
                }, 50);
            });
        });
    </script>
</body>
</html>
