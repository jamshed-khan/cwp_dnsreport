<?php
foreach (['Config', 'CwpApi', 'Resolver', 'Checker', 'Reports', 'Handler'] as $class) {
    require_once __DIR__ . '/src/' . $class . '.php';
}
