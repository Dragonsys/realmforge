<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Renders PHP templates. A ruleset can override any template by putting a file with the same name in
 * rulesets/<key>/views/; otherwise src/Views/ is used. Templates escape every value with e().
 */
class View
{
    /** @var list<string> */
    private array $dirs;

    /** @param array<string,mixed> $shared variables every template gets (config, csrf, ruleset, ...) */
    public function __construct(private array $shared = [], ?string $rulesetViews = null)
    {
        $base = dirname(__DIR__) . '/Views';
        $this->dirs = $rulesetViews !== null && is_dir($rulesetViews) ? [$rulesetViews, $base] : [$base];
    }

    /** A copy that looks in $dir first: a module's own views. */
    public function withDir(string $dir): self
    {
        $copy = clone $this;
        if (is_dir($dir)) {
            $copy->dirs = [$dir, ...$this->dirs];
        }
        return $copy;
    }

    /** True when some views folder has $template. */
    public function has(string $template): bool
    {
        try {
            $this->find($template);
            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    public function share(string $name, mixed $value): void
    {
        $this->shared[$name] = $value;
    }

    /** Render $template inside $layout (null for none). */
    public function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $content = $this->renderFile($this->find($template), $data);
        if ($layout === null) {
            return $content;
        }
        return $this->renderFile($this->find($layout), ['content' => $content] + $data);
    }

    private function find(string $template): string
    {
        if (!preg_match('#^[a-z0-9_/-]+$#', $template) || str_contains($template, '..')) {
            throw new \InvalidArgumentException("Bad template name: $template");
        }
        foreach ($this->dirs as $dir) {
            $file = $dir . '/' . $template . '.php';
            if (is_file($file)) {
                return $file;
            }
        }
        throw new \RuntimeException("Template not found: $template");
    }

    private function renderFile(string $__file, array $__data): string
    {
        extract($this->shared + $__data, EXTR_SKIP);
        extract($__data, EXTR_OVERWRITE);
        ob_start();
        try {
            include $__file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string)ob_get_clean();
    }
}
