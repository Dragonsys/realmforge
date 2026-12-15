<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Database;
use RealmForge\Core\Lang;
use RealmForge\Core\Messages;

/**
 * Sends a player a notice in their mailbox when news concerns them and asks for an answer or a look: an attack on
 * them, aid received,
 * a war declared on them, trade deals, alliance invitations and departures, and treaties. The notice is the news
 * item's wording (lang `news.<event>`), sent in the same transaction as the action that posted it.
 */
final class Notices
{
    /** The news events, posted to an empire, that also become a notice to its player. */
    public const EVENTS = [
        'attacked', 'attack_held', 'camp_struck', 'camp_held', 'aid_received', 'war_on_you',
        'deal_offered', 'deal_accepted', 'deal_declined', 'deal_expired',
        'alliance_invited', 'invite_declined', 'alliance_removed', 'member_left',
        'treaty_offered', 'treaty_accepted', 'treaty_declined', 'treaty_ended',
        'you_fell',
    ];

    public function __construct(private Database $db, private Messages $messages, private Lang $lang) {}

    /** The news.posted listener. @param array<string,mixed> $event */
    public function __invoke(array $event): void
    {
        if (!in_array($event['event'] ?? '', self::EVENTS, true) || !is_int($event['subject_id'] ?? null)) {
            return;
        }
        $user = $this->db->fetchValue('SELECT user_id FROM empires WHERE empire_id = :e', ['e' => $event['subject_id']]);
        if ($user !== null) {
            $this->messages->notify((int)$user, $this->lang->t('news.' . $event['event'], (array)($event['params'] ?? [])));
        }
    }
}
