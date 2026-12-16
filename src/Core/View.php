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
    private Sections $sections;
    /** The URL of the ruleset's stylesheet (RulesetAssets), loaded after the engine's on player pages. */
    private ?string $style = null;
    /** The visitor's theme: the generated stylesheet (/theme.css) and the theme's own sheet from the package; player pages only. */
    private ?string $themeStyle = null;
    private ?string $themeSheet = null;

    /** @param array<string,mixed> $shared variables every template gets (config, csrf, ruleset, ...) */
    public function __construct(private array $shared = [], ?string $rulesetViews = null)
    {
        $base = dirname(__DIR__) . '/Views';
        $this->dirs = $rulesetViews !== null && is_dir($rulesetViews) ? [$rulesetViews, $base] : [$base];
        $this->sections = new Sections();
    }

    /**
     * The ruleset's layout (RulesetInterface::layout()) and its stylesheet's URL. They apply to player pages; templates
     * under admin/ always get the engine's own.
     * @param array<string,mixed> $layout
     */
    public function useLayout(array $layout, ?string $style = null): void
    {
        $this->sections = new Sections($layout);
        $this->style = $style;
    }

    /**
     * The links of the visitor's theme (Themes::links()). Player pages link them, the generated stylesheet right after the
     * engine's own and the theme's sheet last; admin pages never do.
     */
    public function useTheme(?string $style, ?string $sheet = null): void
    {
        $this->themeStyle = $style;
        $this->themeSheet = $sheet;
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
        if ($layout !== null) {
            $this->sections->reset();
        }
        $content = $this->renderFile($this->find($template), $data);
        if ($layout === null) {
            return $content;
        }
        // sections a template kept aside and never placed still print, in the engine's order
        $content .= $this->sections->rest();
        $admin = str_starts_with($template, 'admin/');
        return $this->renderFile($this->find($layout), ['content' => $content, 'adminPage' => $admin,
            'pageWidth' => $admin ? Sections::DEFAULT_WIDTH : $this->sections->width(),
            'rulesetStyle' => $admin ? null : $this->style, 'themeStyle' => $admin ? null : $this->themeStyle,
            'themeSheet' => $admin ? null : $this->themeSheet] + $data);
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
        $ui = $this->sections;
        $__level = ob_get_level();
        ob_start();
        try {
            include $__file;
        } catch (\Throwable $e) {
            $this->sections->reset($__level + 1);
            ob_end_clean();
            throw $e;
        }
        return (string)ob_get_clean();
    }
}
