<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * Where the successful moves leave the board, before any retreat: each unit's place, which units were pushed out and by whom, and
 * the places a unit that was not pushed out ends on.
 *
 * @internal part of Resolver
 */
final readonly class Movement
{
    /**
     * @param array<int,string> $after unit => its place once the moves are made (a unit that was pushed out is still on its own)
     * @param array<int,int> $dislodgedBy unit that was pushed out => the unit whose move took its place
     * @param array<string,true> $occupied the places a unit that was not pushed out ends on
     */
    public function __construct(public array $after, public array $dislodgedBy, public array $occupied) {}

    /**
     * @param array<int,string> $dest mover => the place it enters
     * @param array<int,bool> $success mover => whether its move succeeded
     */
    public static function of(Board $board, array $dest, array $success): self
    {
        $entered = [];
        foreach ($dest as $mover => $place) {
            if ($success[$mover]) {
                $entered[$place] = $mover;
            }
        }
        $after = [];
        $dislodged = [];
        $occupied = [];
        foreach ($board->ids() as $id) {
            $place = $board->units[$id]['place'];
            if (isset($dest[$id]) && $success[$id]) {
                $after[$id] = $dest[$id];
                $occupied[$dest[$id]] = true;
            } elseif (isset($entered[$place])) {
                $after[$id] = $place;
                $dislodged[$id] = $entered[$place];
            } else {
                $after[$id] = $place;
                $occupied[$place] = true;
            }
        }
        return new self($after, $dislodged, $occupied);
    }
}
