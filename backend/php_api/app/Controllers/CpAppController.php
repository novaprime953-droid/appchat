<?php

namespace App\Controllers;

class CpAppController extends AppChatController
{
    public function ranking(bool $isPost, array $rs, array $user): array { return $this->ok($rs, ['list' => []]); }
    public function changeCpState(bool $isPost, array $rs, array $user): array { return $this->ok($rs, ['updated' => true]); }
    public function useCard(bool $isPost, array $rs, array $user): array { return $this->ok($rs, ['used' => true]); }
}
