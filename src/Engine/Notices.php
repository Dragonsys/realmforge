<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Database;
use RealmForge\Core\Lang;
use RealmForge\Core\Messages;

/**
 * Sends a player a notice in their mailbox when news concerns them and asks for an answer or a look: an attack on
 * them, aid received,
 * a war declared on them, trade deals, alliance invitations and departures, treaties, offers and round-wide events. The notice is the news
 * item's wording (lang `news.<event>`), sent in the same transaction as the action that posted it.
 *
 * The public news that a round has ended (`round_ended`, posted before the round's empires are cleared) goes to the
 * player of every empire the round had, fallen or not.
 */
final class Notices
{
    /** The news events, posted to an empire, that also become a notice to its player. */
    public const EVENTS = [
        'attacked', 'attack_held', 'camp_struck', 'camp_held', 'aid_received', 'war_on_you',
        'deal_offered', 'deal_accepted', 'deal_declined', 'deal_expired',
        'alliance_invited', 'invite_declined', 'alliance_removed', 'member_left', 'group_opened', 'group_cancelled', 'group_failed', 'group_dropped',
        'treaty_offered', 'treaty_accepted', 'treaty_declined', 'treaty_ended',
        'you_fell', 'offer_posted', 'round_event_hit',
    ];

    public function __construct(private Database $db, private Messages $messages, private Lang $lang) {}

    /** The news.posted listener. @param array<string,mixed> $event */
    public function __invoke(array $event): void
    {
        if (($event['event'] ?? '') === 'round_ended' && ($event['subject_id'] ?? null) === null && is_int($event['round_id'] ?? null)) {
            $text = $this->lang->t('news.round_ended', (array)($event['params'] ?? []));
            foreach ($this->db->fetchAll('SELECT DISTINCT user_id FROM empires WHERE round_id = :r ORDER BY user_id', ['r' => $event['round_id']]) as $u) {
                $this->messages->notify((int)$u['user_id'], $text);
            }
            return;
        }
        if (!in_array($event['event'] ?? '', self::EVENTS, true) || !is_int($event['subject_id'] ?? null)) {
            return;
        }
        $user = $this->db->fetchValue('SELECT user_id FROM empires WHERE empire_id = :e', ['e' => $event['subject_id']]);
        if ($user !== null) {
            $this->messages->notify((int)$user, $this->lang->t('news.' . $event['event'], (array)($event['params'] ?? [])));
        }
    }
}
