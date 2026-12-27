<?php

declare(strict_types=1);

namespace Quotes;

use RuntimeException;
use Throwable;

final class View
{
    public function __construct(private readonly string $templatesDir)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = []): string
    {
        return $this->capture($this->templatesDir . '/' . ltrim($template, '/'), $data);
    }

    /**
     * Рендерит страницу внутри базового макета templates/layout.php.
     *
     * @param array<string, mixed> $data
     */
    public function page(string $template, array $data = []): string
    {
        $content = $this->capture($this->templatesDir . '/' . $template, $data);
        return $this->capture($this->templatesDir . '/layout.php', $data + ['content' => $content]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function partial(string $template, array $data = []): string
    {
        return $this->render($template, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function capture(string $__file, array $__data): string
    {
        if (!is_file($__file)) {
            throw new RuntimeException('Шаблон не найден: ' . $__file);
        }
        extract($__data, EXTR_SKIP);
        $view = $this;
        ob_start();
        try {
            require $__file;
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        $output = ob_get_clean();
        return $output === false ? '' : $output;
    }
}
