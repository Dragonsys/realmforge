<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * How a family's game looks, straight from its ruleset: the page paths, the layout, the theme and the images, and the rankings columns
 * a family without land, people or net worth has no use for. The using class has a `ruleset` and a `paths` (GamePaths), and builds its
 * navigation() from navigationWithoutEmpire().
 */
trait FamilyGameLook
{
    public function paths(): GamePaths
    {
        return $this->paths;
    }

    /**
     * The ruleset's navigation with the bar's "My empire" link hidden: the core's /empire is not a page of these families, so each of
     * them puts its own links in its place.
     */
    private function navigationWithoutEmpire(): array
    {
        $nav = $this->ruleset->navigation();
        $nav['hide'] = array_values(array_unique([...$nav['hide'], 'empire']));
        return $nav;
    }

    /** The engine columns of the rankings table the family has no use for (it has no land, people or net worth), and the ruleset's own. */
    public function rankingsHide(): array
    {
        return array_values(array_unique([...['land', 'population', 'networth', 'title_points'], ...$this->ruleset->rankingsHide()]));
    }

    public function layout(): array
    {
        return $this->ruleset->layout();
    }

    public function theme(): array
    {
        return $this->ruleset->theme();
    }

    public function images(): array
    {
        return $this->ruleset->images();
    }
}
