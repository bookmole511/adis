<?php

declare(strict_types=1);

function adis_h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function adis_str_len(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function adis_render_navbar(string $active): void
{
    $items = [
        'dashboard' => ['href' => 'index.php', 'label' => '대시보드'],
        'org' => ['href' => 'org.php', 'label' => '부서/사용자'],
        'department_add' => ['href' => 'department_add.php', 'label' => '부서 추가'],
        'user_add' => ['href' => 'user_add.php', 'label' => '사용자 추가'],
    ];
    ?>
    <nav class="navbar navbar-dark bg-primary">
        <div class="container">
            <a class="navbar-brand mb-0 h1 text-white text-decoration-none" href="index.php">
                <i class="bi bi-diagram-3"></i> ADIS
            </a>
            <div class="d-flex align-items-center gap-3 flex-wrap">
                <?php foreach ($items as $key => $item): ?>
                    <a class="navbar-text text-white text-decoration-none<?php echo $active === $key ? ' fw-semibold' : ''; ?>"
                       href="<?php echo adis_h($item['href']); ?>">
                        <?php echo adis_h($item['label']); ?>
                    </a>
                <?php endforeach; ?>
                <span class="navbar-text d-none d-lg-inline">
                    Active Directory Information Synchronization System
                </span>
            </div>
        </div>
    </nav>
    <?php
}
