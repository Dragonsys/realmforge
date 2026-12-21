<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a computer player does with the messages people send it (docs/CORE_SPEC.md#the-language-model-driver). A message is noticed
 * once (a row in `computer_chat`) and answered some minutes later, as a person would, inside the same thread, and only to the person
 * who wrote it.
 *
 * - With the model (the worker, a player whose model may play now, chat on): an in-character reply from the model. The sender's words
 *   reach it only cleaned and inside the data markers. The reply is cut to 280 characters, is refused if it repeats the model's
 *   instructions (LlmText::leaks()) and is never more than 5 an hour from one player, whatever the sender does.
 * - Without it (the scheduler's task, for every other player): now and then a brief stock reply from lang keys `computer.chat.1` to
 *   `computer.chat.N`, with the same hourly cap, and no reply the rest of the time. A person's message gets no answer from a computer
 *   player more often than not; that is a choice, not a fault.
 * - A message older than six hours, from a player who is banned, or to a player taken out is dropped unanswered, and so is anything
 *   when players may not write to each other.
 */
final class ComputerChat
{
    public const PER_HOUR = 5;
    private const MAX_AGE = 21600;
    /** How soon after a message the reply may come, in seconds. */
    private const DELAY_MIN = 90;
    private const DELAY_MAX = 900;
    /** How often a player with no model answers at all. */
    private const STOCK_CHANCE = 0.25;
    public const STOCK_LINES = 6;
    /** The most messages noticed, and answered, in one run. */
    private const BATCH = 20;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private Messages $messages,
        private ComputerLlm $llm,
        private ComputerHost $host,
        private LlmPrompts $prompts,
        private Random $random,
        private Lang $lang,
    ) {}

    /**
     * Notice new messages and answer the ones that are due.
     * @param bool $worker true: answer for the players the model plays; false: stock replies for all the others
     * @return array{replied:int, skipped:int}
     */
    public function run(bool $worker): array
    {
        $done = ['replied' => 0, 'skipped' => 0];
        if (!$this->messages->playersAllowed()) {
            return $done;
        }
        $this->notice();
        $due = $this->db->fetchAll(
            "SELECT ch.message_id, ch.user_id, m.thread_id, m.sender_id, m.subject, m.body, m.sent_at, c.*, s.username AS sender, s.banned AS sender_banned
             FROM computer_chat ch
             JOIN messages m ON m.message_id = ch.message_id
             JOIN computer_players c ON c.user_id = ch.user_id
             JOIN users s ON s.user_id = m.sender_id
             WHERE ch.state = 'pending' AND ch.due_at <= :now ORDER BY ch.due_at, ch.message_id LIMIT " . self::BATCH,
            ['now' => $this->clock->now()]
        );
        foreach ($due as $row) {
            $byModel = $this->llm->chatByWorker($row);
            if ($byModel !== $worker) {
                continue;   // the other kind of run answers this one
            }
            $outcome = $this->handle($row, $byModel);
            if ($outcome === 'later') {
                continue;
            }
            $this->db->execute('UPDATE computer_chat SET state = :s, handled_at = :t WHERE message_id = :id',
                ['s' => $outcome, 't' => $this->clock->now(), 'id' => (int)$row['message_id']]);
            $done[$outcome === 'replied' ? 'replied' : 'skipped']++;
        }
        return $done;
    }

    /** Give every new message to a computer player a row, with the time its answer is due. */
    private function notice(): void
    {
        $now = $this->clock->now();
        $new = $this->db->fetchAll(
            'SELECT m.message_id, m.recipient_id, m.sent_at FROM messages m
             JOIN computer_players c ON c.user_id = m.recipient_id AND c.retired_at IS NULL
             JOIN users s ON s.user_id = m.sender_id AND s.computer = 0
             LEFT JOIN computer_chat ch ON ch.message_id = m.message_id
             WHERE ch.message_id IS NULL AND m.sender_id IS NOT NULL AND m.sent_at >= :since ORDER BY m.message_id LIMIT ' . self::BATCH,
            ['since' => $now - self::MAX_AGE]
        );
        foreach ($new as $m) {
            $delay = (int)$this->random->between(self::DELAY_MIN, self::DELAY_MAX);
            $this->db->execute('INSERT IGNORE INTO computer_chat (message_id, user_id, due_at) VALUES (:m, :u, :due)',
                ['m' => (int)$m['message_id'], 'u' => (int)$m['recipient_id'], 'due' => (int)$m['sent_at'] + $delay]);
        }
    }

    /**
     * Answer one message. @param array<string,mixed> $row
     * @return string `replied`, `skipped` or `later` (not yet: the hourly cap)
     */
    private function handle(array $row, bool $byModel): string
    {
        $now = $this->clock->now();
        $userId = (int)$row['user_id'];
        if ($row['retired_at'] !== null || (int)$row['sender_banned'] === 1 || $now - (int)$row['sent_at'] > self::MAX_AGE) {
            return 'skipped';
        }
        // only the latest message of a thread is answered, and only to the person who wrote it
        $last = (int)$this->db->fetchValue('SELECT MAX(message_id) FROM messages WHERE thread_id = :t', ['t' => (int)$row['thread_id']]);
        if ($last !== (int)$row['message_id']) {
            return 'skipped';
        }
        if ($this->sentLastHour($userId) >= self::PER_HOUR) {
            return 'later';
        }
        if ($byModel) {
            $text = $this->modelReply($row);
        } else {
            $text = $this->random->between(0, 1) < self::STOCK_CHANCE
                ? $this->lang->t('computer.chat.' . (1 + (int)floor($this->random->between(0, self::STOCK_LINES - 0.001)))) : '';
        }
        if ($text === '') {
            return 'skipped';
        }
        try {
            $this->messages->reply($userId, (int)$row['thread_id'], $text);
        } catch (GameError) {
            return 'skipped';
        }
        return 'replied';
    }

    /** Messages the player sent in the last hour, answers or not. */
    private function sentLastHour(int $userId): int
    {
        return (int)$this->db->fetchValue('SELECT COUNT(*) FROM messages WHERE sender_id = :u AND sent_at > :since',
            ['u' => $userId, 'since' => $this->clock->now() - 3600]);
    }

    /** What the model says to the message, fit to send, or '' when there is nothing to send. @param array<string,mixed> $row */
    private function modelReply(array $row): string
    {
        $userId = (int)$row['user_id'];
        $model = $this->llm->model($row);
        $place = $this->host->computerSummary([$userId])[$userId]['name'] ?? '';
        $personality = (string)$row['personality'];
        $difficulty = (string)$row['difficulty'];
        $system = $this->prompts->system(true, ['player' => $this->llm->username($userId), 'empire' => $place, 'game' => $this->host->computerGameName(),
            'personality' => $personality, 'personality_note' => LlmStrategy::PERSONALITIES[$personality] ?? LlmStrategy::PERSONALITIES['builder'],
            'difficulty' => $difficulty, 'difficulty_note' => LlmStrategy::DIFFICULTIES[$difficulty] ?? LlmStrategy::DIFFICULTIES['normal'],
            'max_chars' => LlmText::REPLY_MAX]);
        $user = 'A player named ' . LlmText::clean((string)$row['sender'], 40) . " wrote to you.\n"
            . LlmText::wrap('subject', (string)$row['subject'], 100) . "\n" . LlmText::wrap('message', (string)$row['body'], 600)
            . "\nWrite your reply.";
        $key = $this->llm->settings()->key();
        $answer = $this->llm->complete($model, [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]], null, ComputerLlm::CHAT_TOKENS);
        if (!$answer->ok) {
            $this->llm->log()->record($userId, 'chat', $model, 'error', 0, 0, $answer->costMicro, 0, 0, (string)$answer->error, $key);
            $this->llm->failed($userId);
            return '';
        }
        if ($answer->cutOff) {
            // half a sentence is not sent, and a cut-off answer counts as a failed call
            $this->llm->log()->record($userId, 'chat', $model, 'cutoff', $answer->promptTokens, $answer->completionTokens, $answer->costMicro, 0, 0,
                'cut off at the answer limit; no reply was sent', $key);
            $this->llm->failed($userId);
            return '';
        }
        $this->llm->succeeded($userId);
        $text = LlmText::reply($answer->content);
        if ($text === '' || LlmText::leaks($text, [$system], $key)) {
            $this->llm->log()->record($userId, 'chat', $model, 'blocked', $answer->promptTokens, $answer->completionTokens, $answer->costMicro, 0, 1,
                $text === '' ? 'an empty reply' : 'a reply that repeated the instructions was not sent', $key);
            return '';
        }
        $this->llm->log()->record($userId, 'chat', $model, 'ok', $answer->promptTokens, $answer->completionTokens, $answer->costMicro, 1, 0, $text, $key);
        return $text;
    }
}
