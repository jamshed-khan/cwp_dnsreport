<?php
foreach (['Config', 'CwpApi', 'Resolver', 'Expiry', 'Checker', 'Reports', 'Updater', 'Handler'] as $class) {
    require_once __DIR__ . '/src/' . $class . '.php';
}
