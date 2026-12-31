<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

use RealmForge\Core\Rulesets;

/**
 * What every game family does with a ruleset package (rulesets/<key>/): find its views, and load the classes in its src/ folder.
 */
trait RulesetPackages
{
    public function viewDir(string $ruleset): ?string
    {
        $path = Rulesets::path($ruleset);
        return $path !== null && is_dir("$path/views") ? "$path/views" : null;
    }

    /**
     * The class a ruleset's manifest names (`class`), built from its config: it lives in rulesets/<key>/src/<Class>.php, in the
     * namespace RealmForge\Rulesets\<Key>, and must implement $interface.
     *
     * @template T of object
     * @param array<string,mixed> $config the ruleset's config, with a `class`
     * @param class-string<T> $interface
     * @return T
     */
    private static function packageRuleset(array $config, string $interface): object
    {
        $key = (string)$config['key'];
        self::autoload('RealmForge\\Rulesets\\' . ucfirst($key) . '\\', (string)Rulesets::path($key) . '/src');
        $class = 'RealmForge\\Rulesets\\' . ucfirst($key) . '\\' . $config['class'];
        if (!class_exists($class)) {
            throw new \LogicException("$class is not in the ruleset's src/{$config['class']}.php");
        }
        $ruleset = new $class($config);
        if (!$ruleset instanceof $interface) {
            throw new \LogicException("$class must implement $interface");
        }
        return $ruleset;
    }

    /** Load a ruleset package's classes, in $namespace, from its src/ folder. */
    private static function autoload(string $namespace, string $src): void
    {
        static $registered = [];
        if (isset($registered[$src]) || !is_dir($src)) {
            return;
        }
        $registered[$src] = true;
        spl_autoload_register(static function (string $class) use ($namespace, $src): void {
            if (str_starts_with($class, $namespace)) {
                $file = $src . '/' . str_replace('\\', '/', substr($class, strlen($namespace))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });
    }
}
