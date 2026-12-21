<?php
/**
 * CRON: Kickoff Classes
 * Frequência: 1x/hora (ex: 20:00 para abrir a aula de 20:00)
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/whatsapp_helper.php';

$token_secreto = '83x9aZ2pLQw1'; 
$is_cli = (php_sapi_name() === 'cli');

if (!$is_cli && (!isset($_GET['token']) || $_GET['token'] !== $token_secreto)) {
    http_response_code(403);
    die("Acesso Negado.");
}

$conn = connectDB();
$hoje = date('Y-m-d');
$diaSemana = date('N');

// Encontra aulas que começam AGORA
$stmt = $conn->prepare("SELECT * FROM class_schedule WHERE day_of_week = ? AND is_active = 1 AND COALESCE(lang_id, 'en') COLLATE utf8mb4_unicode_ci IN (SELECT lang_id COLLATE utf8mb4_unicode_ci FROM mentoria_langs WHERE ativo = 1)");
$stmt->execute([$diaSemana]);
$schedules = $stmt->fetchAll(PDO::FETCH_ASSOC);

$now = new DateTime();

foreach ($schedules as $s) {
    $classTime = new DateTime($hoje . ' ' . $s['start_time']);
    
    // Verifica se estamos no exato momento do kickoff (ou se estamos testando manualmente)
    $diff = $now->getTimestamp() - $classTime->getTimestamp();
    $isTest = isset($_GET['test_now']);
    
    // Dispara o kickoff apenas se for O EXATO MOMENTO da aula ou até 5 minutos DEPOIS (0 a 300 segundos).
    // Isso impede que dispare 5 minutos antes dizendo "starting NOW".
    if (($diff >= 0 && $diff <= 600) || $isTest) { 
        
        // Verifica anti-duplicidade para evitar spam se rodar a cada 5 minutos
        $check = $conn->prepare("SELECT id FROM mentoria_auto_logs WHERE tipo = 'class_kickoff' AND data_execucao = ? AND membro_jid = ?");
        $check->execute([$hoje, $s['id']]);
        if ($check->rowCount() > 0 && !isset($_GET['force'])) {
            continue; // Já enviou o kickoff hoje para esta aula
        }
        
        // Conta confirmações
        $stmtCount = $conn->prepare("SELECT COUNT(*) FROM class_attendances WHERE schedule_id = ? AND aula_date = ?");
        $stmtCount->execute([$s['id'], $hoje]);
        $attendees = $stmtCount->fetchColumn();
        
        $sessionType = $s['session_type'] ?? 'teacher_class';
        $minQuorum = ($sessionType === 'student_practice') ? 2 : 1;

        if ($attendees >= $minQuorum) {
            // Remove o https:// caso exista no banco
            $cleanLink = str_replace(['https://', 'http://'], '', $s['meet_link']);
            
            $lang = !empty($s['lang_id']) ? $s['lang_id'] : 'en';
            $config = getMentoriaConfig($lang);
            $tplKey = ($sessionType === 'student_practice') ? 'practice_kickoff' : 'class_kickoff';
            $defaultTpl = ($lang === 'es')
                ? (($sessionType === 'student_practice') 
                    ? "🎉 *¡La sesión de práctica está comenzando AHORA!*\n\nIngresa a la sala aquí: {link}\n\n¡Que tengan una excelente conversación! 🗣️"
                    : "🎉 *¡La clase con el profesor está comenzando AHORA!*\n\nIngresa a la sala aquí: {link}\n\n¡Que tengan una excelente sesión! 🗣️")
                : (($sessionType === 'student_practice') 
                    ? "🎉 *The Practice Session is starting NOW!*\n\nJoin the room here: {link}\n\nHave a great conversation! 🗣️"
                    : "🎉 *The Class is starting NOW!*\n\nJoin the room here: {link}\n\nHave a great session! 🗣️");
            $tpl = $config['templates'][$tplKey] ?? $defaultTpl;
            $msg = str_replace('{link}', $cleanLink, $tpl);
            $msg = str_replace('{horario}', formatTime12h($classTime), $msg);
            
            $dedupKey = "class_kickoff_{$s['id']}_{$hoje}";
            enviarWhatsApp($s['group_jid'], $msg, 'class_kickoff', null, 'high', $dedupKey);
            $conn->prepare("INSERT INTO mentoria_auto_logs (tipo, data_execucao, membro_jid) VALUES ('class_kickoff', ?, ?)")->execute([$hoje, $s['id']]);
            echo "Sessão " . $s['start_time'] . " iniciada!\n";
        }
    }
}
echo "Kickoff check finished.";
