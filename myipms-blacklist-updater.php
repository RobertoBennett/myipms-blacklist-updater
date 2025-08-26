<?php
/*
 * Plugin Name: Myip.ms Blacklist Updater
 * Description: Автоматическое обновление .htaccess с черным списком IP от Myip.ms
 * Plugin URI: https://yoursite.com/
 * Version: 1.2
 * Author: Robert Bennett
 * Text Domain: Myip.ms Blacklist Updater
*/

register_activation_hook(__FILE__, 'myipms_activate_cron');
function myipms_activate_cron() {
    if (!wp_next_scheduled('myipms_update_blacklist')) {
        wp_schedule_event(time(), 'hourly', 'myipms_update_blacklist');
    }
}

register_deactivation_hook(__FILE__, 'myipms_deactivate_cron');
function myipms_deactivate_cron() {
    wp_clear_scheduled_hook('myipms_update_blacklist');
}

add_action('myipms_update_blacklist', 'myipms_update_htaccess');
function myipms_update_htaccess() {
    $htaccess_path = rtrim(ABSPATH, "/ ") . "/.htaccess";
    $backup_path = $htaccess_path . '.bak';
    $temp_path = $htaccess_path . '.tmp';

    // Создаем резервную копию
    if (!@copy($htaccess_path, $backup_path)) {
        error_log('Myip.ms Error: Backup creation failed');
        return;
    }

    // Получаем и проверяем данные
    $data = myipms_fetch_and_validate('http://myip.ms/files/blacklist/htaccess/latest_blacklist.txt');
    $data2 = myipms_fetch_and_validate('http://myip.ms/files/blacklist/htaccess/latest_blacklist_users_submitted.txt');

    // Формируем новое содержимое
    $marker = "## BLACKLIST IP AUTO ADDED ##";
    $original_content = myipms_get_original_content($htaccess_path, $marker);
    
    $new_content = trim($original_content) . "\n\n" . $marker . "\n\n" . trim($data);
    if (!empty($data2)) {
        $new_content .= "\n\n" . trim($data2);
    }

    // Записываем во временный файл
    if (!@file_put_contents($temp_path, $new_content)) {
        error_log('Myip.ms Error: Temporary file write failed');
        return;
    }

    // Проверяем синтаксис
    if (!myipms_validate_htaccess($temp_path)) {
        error_log('Myip.ms Error: Htaccess validation failed');
        @unlink($temp_path);
        return;
    }

    // Заменяем оригинальный файл
    if (!@rename($temp_path, $htaccess_path)) {
        error_log('Myip.ms Error: File replacement failed');
        @unlink($temp_path);
        return;
    }

    // Проверяем работоспособность сайта
    myipms_check_server_status($htaccess_path, $backup_path);
}

function myipms_fetch_and_validate($url) {
    $content = @file_get_contents($url);
    if (!$content) return '';

    $valid_lines = [];
    $buffer = '';
    
    foreach (explode("\n", $content) as $line) {
        $line = trim($line);
        $buffer .= $line;
        
        if (myipms_validate_line($buffer)) {
            $valid_lines[] = $buffer;
            $buffer = '';
        } else {
            $buffer .= ' ';
        }
    }
    
    return implode("\n", $valid_lines);
}

function myipms_validate_line($line) {
    if (empty($line)) return true;
    
    // Разрешенные паттерны
    $patterns = [
        '/^#/',  // Комментарии
        '/^Deny from \d{1,3}(\.\d{1,3}){3}$/i',
        '/^RewriteRule \^.*$/i',
        '/^<IfModule mod_rewrite\.c>$/i',
        '/^<\/IfModule>$/i',
        '/^Options\s+/i',
        '/^\s*$/' // Пустые строки
    ];

    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $line)) {
            return true;
        }
    }
    
    return false;
}

function myipms_get_original_content($path, $marker) {
    $content = @file_get_contents($path);
    if (!$content) return '';
    
    $pos = stripos($content, $marker);
    return ($pos !== false) ? trim(substr($content, 0, $pos)) : trim($content);
}

function myipms_validate_htaccess($path) {
    // Проверка базового синтаксиса через apachectl (требует права sudo)
    /*
    if (shell_exec('apachectl -t -f ' . escapeshellarg($path)) === false) {
        return false;
    }
    */
    
    // Базовая проверка незакрытых тегов
    $content = file_get_contents($path);
    if (preg_match_all('/<(\w+)/', $content, $open_tags)) {
        foreach ($open_tags[1] as $tag) {
            if (!preg_match('/<\/' . $tag . '>/', $content)) {
                return false;
            }
        }
    }
    return true;
}

function myipms_check_server_status($htaccess_path, $backup_path) {
    $test_url = home_url('/?myipms_test=' . time());
    
    $response = wp_remote_get($test_url, [
        'timeout' => 30,
        'sslverify' => false
    ]);
    
    $status_code = wp_remote_retrieve_response_code($response);
    
    if ($status_code === 500) {
        error_log('Myip.ms Critical: 500 Error detected. Restoring backup.');
        @rename($backup_path, $htaccess_path);
        @unlink($htaccess_path . '.tmp');
    }
}
?>