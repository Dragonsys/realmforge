<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a game family lets the admin's player editor change in a player's game (FamilyGame::playerEditor()): the empire,
 * character or ship in the running round. The editor page is one form: the core shows the account's fields and the fields
 * describe() returns (filled in with the current values), and one save calls apply() with what was posted; the core never
 * learns what the family's game is made of. Every change is made with the caller's transaction open, so all of it commits or
 * rolls back together with the admin log rows.
 */
interface PlayerEditor
{
    /**
     * The player's game in the running round, for the editor page; null when the player has none (or no round runs).
     * `heading` is the section's title and `facts` are label => text lines. `fields` are the form's fields, in order, each with
     * a `name` (the key apply() finds its value under; `amount[land][plains]` is the key `amount`, then `land`, then `plains`),
     * a `label`, a `type`, and the current `value`. The types: `text`; `number` (whole numbers) and `decimal`, which may have
     * `min` and `max`; `choice`, a select with its `options` (value => label); `checkbox`, an action that is done when it is
     * ticked (it starts ticked when `value` is `1`, and it is posted as `1`); and `note`, a paragraph of text in `label`, with
     * no value. A field may carry a `group` title that collects the fields after it under a sub-heading, and a `note` with a
     * line of help.
     * @return ?array{heading:string, facts:array<string,string>, fields:list<array{name:string, label:string, type:string,
     *     value:string, min?:string, max?:string, options?:array<string,string>, group?:string, note?:string}>}
     */
    public function describe(int $userId): ?array;

    /**
     * Make the changes the form asks for: $input is the posted fields (name => text, or nested arrays). A field that holds
     * the current value, and a checkbox that is not ticked, ask for nothing. Returns one entry for each change made, in the
     * order they were made, with what the admin log records and what the admin is told; an empty list when nothing differs.
     * @param array<string,mixed> $input
     * @return list<array{action:string, changes:array<string,mixed>, notice:string}> `action` is the log's key (`empire.rename`)
     * @throws GameError when a change is refused; the caller rolls everything back then
     */
    public function apply(int $userId, array $input): array;
}
