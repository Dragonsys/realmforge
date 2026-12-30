<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\FamilyGame;
use RealmForge\Core\Lang;
use RealmForge\Core\RoundEndLine;
use RealmForge\Core\Rulesets;
use RealmForge\Core\View;

/** The public pages: the front page, the rankings, the news feed, the round's settings, and the Hall of Fame of past rounds. */
class HomeController
{
    /** @param ?FamilyGame $game null while the server's ruleset is not a whole game yet */
    public function __construct(private View $view, private ?FamilyGame $game = null, private ?Lang $lang = null) {}

    public function index(): string
    {
        $round = $this->game?->rounds()->current();
        return $this->view->render('home', [
            'playable' => $this->game !== null,
            'round' => $round,
            'pending' => $round !== null && $this->game->rounds()->pending($round),
            'top' => $round === null ? [] : $this->game->rankings($round['round_id'], 10, ''),
            'hideColumns' => $this->game?->rankingsHide() ?? [],
            'titles' => $round === null ? [] : $this->game->titles($round['round_id']),
        ]);
    }

    /**
     * The sort the rankings page may use: a column the ruleset hides (rankings.hide) is not sorted by, so a request for one
     * gets the default order (an empty sort), and no other column is looked at here.
     * @param list<string> $hide
     */
    public static function sortFor(string $sort, array $hide): string
    {
        return in_array($sort === 'points' ? 'title_points' : $sort, $hide, true) ? '' : $sort;
    }

    public function rankings(): string
    {
        $round = $this->game?->rounds()->current();
        $hide = $this->game?->rankingsHide() ?? [];
        $sort = self::sortFor((string)($_GET['sort'] ?? ''), $hide);
        return $this->view->render('rankings', [
            'title' => $this->lang?->page('rankings') ?? 'Rankings',
            'round' => $round,
            'sort' => $sort,
            'hideColumns' => $hide,
            'rows' => $round === null ? [] : $this->game->rankings($round['round_id'], 500, $sort),
            'fallen' => $round === null ? [] : $this->game->fallen($round['round_id']),
            'titles' => $round === null ? [] : $this->game->titles($round['round_id']),
        ]);
    }

    /** The past rounds, each with its winner, and the latest round's Hall of Fame. */
    public function hallOfFame(): string
    {
        $past = $this->game?->rounds()->past(100) ?? [];
        $latest = $past[0] ?? null;
        $fame = $latest === null ? [] : ($this->game?->rounds()->hallOfFame($latest['round_id']) ?? []);
        $fameLang = $latest === null ? null : $this->roundLang($latest['ruleset']);
        return $this->view->render('hall_of_fame', [
            'title' => $this->lang?->page('hall_of_fame') ?? 'Hall of Fame',
            'past' => array_map(function (array $r): array {
                // first place may be shared (a family that ranks ties): then nobody is the winner, and the row names those who share it
                $leaders = $this->game?->rounds()->leaders($r['round_id']) ?? [];
                return $r + ['winner' => count($leaders) === 1 ? $leaders[0] : null, 'shared' => count($leaders) > 1 ? $leaders : [],
                    'ruleset_name' => Rulesets::name($r['ruleset'])];
            }, $past),
            'latest' => $latest,
            'fame' => $fame,
            'fameLang' => $fameLang,
            'endLine' => $latest === null ? null : $this->endLine($latest, $fame, $fameLang),
        ]);
    }

    /**
     * How the round ended, in a line worded by the ruleset it was played with (RoundEndLine); null for a round that ended before its
     * reason was kept, and when there are no words to say it in.
     * @param array{round_id:int, name:string, end_reason:?string} $round
     * @param array<string,list<array<string,mixed>>> $fame the round's Hall of Fame by category
     */
    private function endLine(array $round, array $fame, ?Lang $words): ?string
    {
        return $this->game === null || $words === null ? null
            : RoundEndLine::of($words, $round, $this->game->rounds()->leaders($round['round_id']), isset($fame['winner']));
    }

    /** One past round: its Hall of Fame and its final standings. */
    public function pastRound(string $id): string
    {
        $game = $this->game;
        $round = null;
        foreach ($game === null ? [] : $game->rounds()->past(500) as $r) {
            if ((string)$r['round_id'] === $id) {
                $round = $r;
            }
        }
        if ($game === null || $round === null) {
            http_response_code(404);
            return $this->view->render('error', ['title' => 'Not found', 'message' => 'There is no finished round with that number.']);
        }
        $fame = $game->rounds()->hallOfFame($round['round_id']);
        $fameLang = $this->roundLang($round['ruleset']);
        return $this->view->render('past_round', [
            'title' => (string)$round['name'],
            'round' => $round + ['ruleset_name' => Rulesets::name($round['ruleset'])],
            'fame' => $fame,
            'fameLang' => $fameLang,
            'endLine' => $this->endLine($round, $fame, $fameLang),
            'results' => $game->rounds()->results($round['round_id'], 500),
        ]);
    }

    /**
     * The words of the ruleset a past round was played with, so its Hall of Fame and standings read as that game did even when
     * the server has since switched to another one. A ruleset this server no longer has is read in the running game's words.
     */
    private function roundLang(string $ruleset): ?Lang
    {
        if ($this->lang === null) {
            return null;
        }
        try {
            Rulesets::load($ruleset);
        } catch (\RuntimeException) {
            return $this->lang;
        }
        return $this->lang->forRuleset($ruleset);
    }

    /** The running round's settings, in the sections its family gives (FamilyGame::roundInfo()); a note when none runs. */
    public function round(): string
    {
        $round = $this->game?->rounds()->current();
        return $this->view->render('round', [
            'title' => $this->lang?->t('round.page_title') ?? 'Round settings',
            'round' => $round,
            'sections' => $round === null ? [] : $this->game->roundInfo($round['round_id']),
        ]);
    }

    public function news(): string
    {
        $round = $this->game?->rounds()->current();
        return $this->view->render('news', [
            'title' => $this->lang?->page('news') ?? 'News',
            'round' => $round,
            'items' => $round === null ? [] : $this->game->news()->feed($round['round_id'], 100),
        ]);
    }
}
