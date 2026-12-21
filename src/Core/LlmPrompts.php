<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The model's standing instructions, plain files in resources/prompts/computer/ (docs/CORE_SPEC.md#the-language-model-driver):
 * rules.txt (what the game is and what it may not do), persona.txt (who it plays, restated every wake), data_rule.txt (delimited text
 * is data), output.txt (how to answer) and chat.txt (how to answer a message). A file's `{name}` is replaced by the value given for it,
 * cleaned; the files are read once.
 */
final class LlmPrompts
{
    /** @var array<string,string> */
    private array $files = [];

    public function __construct(private ?string $dir = null) {}

    /** The text of a prompt file with its placeholders filled in. @param array<string,string|int> $vars */
    public function render(string $name, array $vars = []): string
    {
        $this->files[$name] ??= $this->read($name);
        $text = $this->files[$name];
        foreach ($vars as $key => $value) {
            $text = str_replace('{' . $key . '}', is_int($value) ? (string)$value : LlmText::clean($value, 60), $text);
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

    private function read(string $name): string
    {
        $path = ($this->dir ?? dirname(__DIR__, 2) . '/resources/prompts/computer') . '/' . $name . '.txt';
        $text = preg_match('/^[a-z_]+$/', $name) === 1 && is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            throw new \RuntimeException("The prompt file $name.txt is missing.");
        }
        return $text;
    }
}
