<?php
require '../config.php';
$conn = connectDB();
$stmt = $conn->prepare("UPDATE settings SET setting_value = '@compromisso27' WHERE setting_key = 'hosts_app_password'");
$stmt->execute();
if ($stmt->rowCount() == 0) {
    $conn->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('hosts_app_password', '@compromisso27')");
}
echo 'Senha do Hosts App atualizada!';
?>
