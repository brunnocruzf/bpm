<?php

namespace App\Flow;

/**
 * Ícones escolhíveis para um fluxo: identificadores Lucide (kebab-case) de uma lista fixa.
 * O back guarda só o identificador; quem desenha o SVG é o front. Ampliar a lista é aditivo;
 * nunca remover nem renomear um identificador já gravado sem migration de dados.
 */
final class FlowIcons
{
    public const MESSAGE = 'Ícone inválido.';

    public const ALL = [
        // Geral
        'workflow', 'file-text', 'clipboard-list', 'clipboard-check', 'folder-open', 'inbox', 'send', 'mail',
        'calendar-days', 'bell', 'star', 'flag', 'bookmark', 'tag',
        // Financeiro
        'wallet', 'banknote', 'credit-card', 'receipt', 'landmark', 'piggy-bank', 'calculator', 'hand-coins',
        'chart-no-axes-combined', 'badge-dollar-sign',
        // Compras e logística
        'shopping-cart', 'package', 'truck', 'warehouse', 'boxes', 'store', 'container', 'forklift',
        'package-check', 'route',
        // Pessoas e RH
        'users', 'user-plus', 'user-check', 'id-card', 'briefcase', 'graduation-cap', 'heart-pulse', 'plane',
        'building-2', 'umbrella',
        // Qualidade e segurança
        'shield-check', 'badge-check', 'siren', 'hard-hat', 'flask-conical', 'search-check', 'scale', 'gavel',
        'file-pen', 'lock-keyhole',
        // TI e manutenção
        'laptop', 'server', 'wrench', 'settings', 'key-round', 'monitor', 'headset', 'bug', 'cpu', 'database',
        // Operação e comercial
        'handshake', 'megaphone', 'target', 'leaf', 'factory', 'fuel', 'zap', 'gauge', 'hammer', 'lightbulb',
    ];

    public static function isValid(mixed $icon): bool
    {
        return is_string($icon) && in_array($icon, self::ALL, true);
    }
}
