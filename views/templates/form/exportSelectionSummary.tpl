<?php
$escape = static function (string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$sections = [
    [
        'title' => __('Classes (%d)', count($classes)),
        'cssClass' => 'selection-summary-classes',
        'icon' => 'folder',
        'entries' => $classes,
    ],
    [
        'title' => __('Individual resources (%d)', count($instances)),
        'cssClass' => 'selection-summary-individual',
        'icon' => 'item',
        'entries' => $instances,
    ],
];
?>
<div class="resource-selection-summary export export-selection-summary">
    <header class="selection-summary-overview">
        <p><?= $escape(__('%d resources', $total)) ?></p>
    </header>
    <?php foreach ($sections as $section): ?>
        <?php if (!empty($section['entries'])): ?>
            <div class="list-container <?= $escape($section['cssClass']) ?>">
                <div class="container-title"><h6><?= $escape($section['title']) ?></h6></div>
                <div class="container-content">
                    <div class="resource-list">
                        <ul class="selection-summary-list">
                            <?php foreach ($section['entries'] as $entry): ?>
                                <li><a href="#" title="<?= $escape((string)($entry['label'] ?? '')) ?>">
                                    <span class="icon-<?= $escape($section['icon']) ?>"></span>
                                    <span class="selection-summary-item-text">
                                        <span class="selection-summary-item-label"><?=
                                            $escape((string)($entry['label'] ?? ''))
                                        ?></span>
                                        <?php if ((string)($entry['classLabel'] ?? '') !== ''): ?>
                                            <span class="selection-summary-item-class"><?=
                                                $escape((string)$entry['classLabel'])
                                            ?></span>
                                        <?php endif; ?>
                                    </span>
                                </a></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
