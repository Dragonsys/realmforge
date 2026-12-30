<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The model's standing instructions, plain files in resources/prompts/computer/ (docs/CORE_SPEC.md#the-language-model-driver):
 * rules.txt (what the game is and what it may not do), persona.txt (who it plays, restated every wake), data_rule.txt (delimited text
 * is data), output.txt (how to answer) and chat.txt (how to answer a message). A file's `{name}` is replaced by the value given for it,
 * cleaned (to 60 characters; the engine's own one-line notes on a personality and a skill, whose names end in `_note`, to 240); the files are read once.
 *
 * A family that plays differently from the empire games gives its own wording: with a `$family` a file in resources/prompts/computer/<family>/
 * is read in place of the one of the same name here (the others are shared), `$personalities` replaces the empire games' one-line
 * descriptions of the four personalities, and `$thing` names what the player runs (`empire`, `side`).
 */
final class LlmPrompts
{
    /** @var array<string,string> */
    private array $files = [];

    /** @param array<string,string> $personalities a description for each personality the family's strategy knows; the empire games' stand in for any it leaves out */
    public function __construct(private ?string $dir = null, private ?string $family = null, private array $personalities = [], private string $thing = 'empire') {}

    /** The text of a prompt file with its placeholders filled in. @param array<string,string|int> $vars */
    public function render(string $name, array $vars = []): string
    {
        $this->files[$name] ??= $this->read($name);
        $text = $this->files[$name];
        foreach ($vars as $key => $value) {
            $text = str_replace('{' . $key . '}', is_int($value) ? (string)$value : LlmText::clean($value, str_ends_with($key, '_note') ? 240 : 60), $text);
        }
        return trim($text);
    }

    /**
     * The system message: rules, who is playing, the rule about data and what to answer with.
     * @param array<string,string|int> $vars
     */
    public function system(bool $chat, array $vars): string
    {
        return implode("\n\n", [$this->render('rules'), $this->render('persona', $vars), $this->render('data_rule'),
            $this->render($chat ? 'chat' : 'output', $vars)]);
    }

    /** How the persona reads for a personality: the family's own words, else the empire games'. */
    public function personality(string $key): string
    {
        return $this->personalities[$key] ?? LlmStrategy::PERSONALITIES[$key] ?? LlmStrategy::PERSONALITIES['builder'];
    }

    /** What the player runs, as the model is told (`empire` for the empire games). */
    public function thing(): string
    {
        return $this->thing;
    }

    /** Whether the model is told how many turns it may spend: the empire games spend them, a family of sealed orders does not. */
    public function spendsTurns(): bool
    {
        return $this->family === null;
    }

    private function read(string $name): string
    {
        $base = $this->dir ?? dirname(__DIR__, 2) . '/resources/prompts/computer';
        $path = $base . '/' . $name . '.txt';
        if ($this->family !== null && preg_match('/^[a-z]+$/', $this->family) === 1 && is_file($base . '/' . $this->family . '/' . $name . '.txt')) {
            $path = $base . '/' . $this->family . '/' . $name . '.txt';
        }
        $text = preg_match('/^[a-z_]+$/', $name) === 1 && is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            throw new \RuntimeException("The prompt file $name.txt is missing.");
        }
        return $text;
    }
}
