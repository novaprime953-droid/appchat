<?php

namespace App\Controllers;

class GameAppController extends AppChatController
{
    public function list(bool $isPost, array $rs, array $user): array
    {
        $games = $this->all('SELECT * FROM games WHERE state = 9 ORDER BY sort_order ASC, id ASC');
        foreach ($games as &$game) {
            $game['gid'] = (int) $game['id'];
            $game['type'] = (int) ($game['type'] ?? 1);
            $game['config'] = is_array($game['config'] ?? null) ? $game['config'] : [];

        }
        unset($game);
        // Retain list/id for existing consumers, and games/gid for the room client.
        return $this->ok($rs, ['list' => $games, 'games' => $games, 'config' => []]);
    }

    public function gamePixConfig(bool $isPost, array $rs, array $user): array
    {
        $gamePixConfig = [
            ["key"=> "", "label"=> "All"], ["key"=> "hidden-object", "label"=> "Hidden Object"], ["key"=> "match-3", "label"=> "Match 3"], ["key"=> "2048", "label"=> "2048"], ["key"=> "battle", "label"=> "Battle"], ["key"=> "simulation", "label"=> "Simulation"], ["key"=> "memory", "label"=> "Memory"], ["key"=> "arcade", "label"=> "Arcade"], ["key"=> "kids", "label"=> "Kids"], ["key"=> "drawing", "label"=> "Drawing"], ["key"=> "ball", "label"=> "Ball"], ["key"=> "stickman", "label"=> "Stickman"], ["key"=> "sports", "label"=> "Sports"], ["key"=> "fighting", "label"=> "Fighting"], ["key"=> "adventure", "label"=> "Adventure"], ["key"=> "puzzle", "label"=> "Puzzle"], ["key"=> "shooter", "label"=> "Shooter"], ["key"=> "educational", "label"=> "Educational"]
        ];
        $blocked_game_ids = [];
        return $this->ok($rs, ['gamePixConfig' => $gamePixConfig, 'blocked_game_ids' => $blocked_game_ids]);
    }
}
