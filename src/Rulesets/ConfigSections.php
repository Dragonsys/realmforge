<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

use RealmForge\Core\Images;
use RealmForge\Core\Themes;

/**
 * The core's page sections of a ruleset that reads its config straight from `$this->config`: navigation, paths, layout, theme, images
 * and messages. Every family's config-backed ruleset has them the same way, so they live here once.
 */
trait ConfigSections
{
    public function navigation(): array
    {
        $n = $this->config['navigation'] ?? [];
        $links = [];
        foreach ($n['links'] ?? [] as $l) {
            $links[] = ['key' => (string)$l['key'], 'label' => (string)$l['label'], 'path' => (string)$l['path'],
                'audience' => (string)($l['audience'] ?? 'all')];
        }
        return ['hide' => array_map('strval', $n['hide'] ?? []), 'order' => array_map('strval', $n['order'] ?? []), 'links' => $links];
    }

    public function paths(): array
    {
        $out = [];
        foreach (is_array($this->config['paths'] ?? null) ? $this->config['paths'] : [] as $from => $to) {
            if (is_string($to) && (string)$from !== $to) {
                $out[(string)$from] = $to;
            }
        }
        return $out;
    }

    public function layout(): array
    {
        $l = $this->config['layout'] ?? [];
        $pages = [];
        foreach ($l['pages'] ?? [] as $page => $set) {
            $place = [];
            foreach ($set['place'] ?? [] as $column => $keys) {
                $place[(string)$column] = array_map('strval', $keys);
            }
            $pages[(string)$page] = ['columns' => (int)($set['columns'] ?? 1),
                'proportion' => isset($set['proportion']) ? (string)$set['proportion'] : null, 'place' => $place];
        }
        return ['width' => isset($l['width']) ? (string)$l['width'] : null, 'pages' => $pages];
    }

    public function theme(): array
    {
        $themes = [];
        foreach (is_array($this->config['themes'] ?? null) ? $this->config['themes'] : [] as $key => $def) {
            $themes[(string)$key] = Themes::definition($def);
        }
        return ['base' => Themes::definition($this->config['theme'] ?? null), 'themes' => $themes,
            'default' => isset($this->config['default_theme']) ? (string)$this->config['default_theme'] : null];
    }

    public function images(): array
    {
        return Images::normalize($this->config['images'] ?? null);
    }

    public function messages(): array
    {
        return ['players' => (bool)($this->config['messages']['players'] ?? true)];
    }
}
