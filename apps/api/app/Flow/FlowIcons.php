<?php

namespace App\Flow;

/**
 * Ícones escolhíveis para um fluxo: identificadores Lucide (kebab-case) de uma lista fixa (329 em 15 grupos).
 * O back guarda só o identificador; quem desenha o SVG é o front. Ampliar a lista é aditivo;
 * nunca remover nem renomear um identificador já gravado sem migration de dados.
 */
final class FlowIcons
{
    public const MESSAGE = 'Ícone inválido.';

    public const ALL = [
        // Geral
        'workflow', 'file-text', 'clipboard-list', 'clipboard-check', 'folder-open', 'inbox', 'send', 'mail',
        'calendar-days', 'bell', 'star', 'flag', 'bookmark', 'tag', 'list-checks', 'files', 'folder-kanban',
        'archive', 'paperclip', 'link', 'pin', 'history', 'clock', 'hourglass',
        // Financeiro
        'wallet', 'banknote', 'credit-card', 'receipt', 'landmark', 'piggy-bank', 'calculator', 'hand-coins',
        'chart-no-axes-combined', 'badge-dollar-sign', 'coins', 'circle-dollar-sign', 'percent', 'trending-up',
        'trending-down', 'chart-pie', 'chart-column', 'chart-line', 'wallet-cards', 'receipt-text', 'badge-percent',
        'vault', 'euro', 'dollar-sign',
        // Compras e logística
        'shopping-cart', 'package', 'truck', 'warehouse', 'boxes', 'store', 'container', 'forklift', 'package-check',
        'route', 'shopping-bag', 'package-open', 'package-plus', 'package-search', 'package-x', 'barcode', 'qr-code',
        'scan-barcode', 'ship', 'plane-takeoff', 'train-front', 'map-pin', 'tags', 'shopping-basket',
        // Pessoas e RH
        'users', 'user-plus', 'user-check', 'id-card', 'briefcase', 'graduation-cap', 'heart-pulse', 'plane',
        'building-2', 'umbrella', 'user', 'user-round', 'user-minus', 'user-x', 'user-cog', 'users-round', 'contact',
        'baby', 'accessibility', 'award', 'trophy', 'medal', 'smile', 'hand-heart',
        // Qualidade e segurança
        'shield-check', 'badge-check', 'siren', 'hard-hat', 'flask-conical', 'search-check', 'scale', 'gavel',
        'file-pen', 'lock-keyhole', 'shield', 'shield-alert', 'lock', 'lock-open', 'fingerprint', 'eye',
        'triangle-alert', 'octagon-alert', 'circle-check', 'circle-x', 'circle-alert', 'ban', 'microscope',
        'test-tube',
        // TI e manutenção
        'laptop', 'server', 'wrench', 'settings', 'key-round', 'monitor', 'headset', 'bug', 'cpu', 'database',
        'smartphone', 'tablet', 'printer', 'keyboard', 'mouse', 'wifi', 'cloud', 'hard-drive', 'network', 'terminal',
        'code', 'git-branch', 'usb', 'plug',
        // Operação e comercial
        'handshake', 'megaphone', 'target', 'leaf', 'factory', 'fuel', 'zap', 'gauge', 'hammer', 'lightbulb',
        'rocket', 'presentation', 'briefcase-business', 'building', 'tractor', 'drill', 'ruler', 'paintbrush',
        'scissors', 'pickaxe', 'cog', 'construction', 'shovel', 'bolt',
        // Comunicação
        'message-square', 'message-circle', 'messages-square', 'phone', 'phone-call', 'mail-open', 'at-sign', 'rss',
        'share-2', 'forward', 'reply', 'mic', 'video', 'radio', 'newspaper', 'languages', 'quote', 'captions',
        'send-horizontal', 'bell-ring', 'speech', 'mailbox',
        // Documentos
        'file', 'file-check', 'file-x', 'file-plus', 'file-search', 'file-spreadsheet', 'file-chart-column',
        'file-lock', 'file-clock', 'file-badge', 'book-open', 'book', 'notebook', 'library', 'scroll-text',
        'sticky-note', 'text', 'pencil', 'pen-line', 'highlighter', 'stamp', 'folder-lock', 'folder-check',
        'folder-search',
        // Saúde e bem-estar
        'heart', 'activity', 'pill', 'syringe', 'stethoscope', 'thermometer', 'ambulance', 'cross', 'hospital',
        'dumbbell', 'apple', 'brain', 'ear', 'bed', 'bandage', 'heart-handshake', 'glasses', 'bone',
        // Educação e ciência
        'book-marked', 'school', 'library-big', 'pencil-ruler', 'brain-circuit', 'atom', 'flask-round', 'telescope',
        'globe', 'notebook-pen', 'square-pen', 'backpack', 'sigma', 'pi', 'binary', 'earth',
        // Viagens e eventos
        'car', 'bus', 'bike', 'hotel', 'bed-double', 'tent', 'map', 'compass', 'luggage', 'ticket', 'calendar-check',
        'calendar-clock', 'calendar-plus', 'party-popper', 'camera', 'image', 'music', 'utensils', 'coffee', 'gift',
        // Ambiente e utilidades
        'sun', 'moon', 'cloud-rain', 'droplets', 'flame', 'wind', 'snowflake', 'trees', 'sprout', 'recycle',
        'trash-2', 'lamp', 'plug-zap', 'battery-charging', 'waves', 'mountain', 'fan', 'thermometer-sun', 'droplet',
        'shower-head',
        // Processo e estrutura
        'git-merge', 'split', 'merge', 'shuffle', 'repeat', 'refresh-cw', 'arrow-right-left', 'list-ordered',
        'layers', 'layout-dashboard', 'kanban', 'table', 'grid-2x2', 'blocks', 'puzzle', 'shapes', 'milestone',
        'list-todo', 'list-filter', 'circle-dot', 'diamond', 'square-check', 'git-pull-request', 'undo-2',
        // Símbolos
        'crown', 'gem', 'sparkles', 'wand-sparkles', 'palette', 'infinity', 'hash', 'anchor', 'flag-triangle-right',
        'badge', 'bot', 'dices', 'gamepad-2', 'shirt', 'footprints', 'hand', 'thumbs-up',
    ];

    public static function isValid(mixed $icon): bool
    {
        return is_string($icon) && in_array($icon, self::ALL, true);
    }
}
