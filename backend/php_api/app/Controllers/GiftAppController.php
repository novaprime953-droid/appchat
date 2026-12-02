<?php

namespace App\Controllers;

class GiftAppController extends LiveAppController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $type = (string) ($_POST['type'] ?? '');
        $params = [];
        $where = 'state = 9';
        if ($type === 'sticker') {
            $where .= ' AND type = 7';
        }
        $rows = $this->all("SELECT * FROM gifts WHERE $where ORDER BY sort_order ASC", $params);
        $gifts = [];
        foreach ($rows as $gift) {
            $gifts[] = [
                'id' => (int) $gift['id'],
                'type' => (int) $gift['type'],
                'mark' => (int) $gift['mark'],
                'name' => $gift['name'],
                'coins' => (int) $gift['coins'],
                'icon' => $this->image($gift['icon'] ?? ''),
                'anim' => $this->image($gift['anim'] ?? ''),
                'isAllNotify' => (int) $gift['is_all_notify'],
                'isCp' => (int) $gift['is_cp'],
            ];
        }
        $u = $this->findUser($this->uid($user));
        return $this->ok($rs, ['gifts' => $gifts, 'coins' => (int) ($u['coins'] ?? 0)]);
    }
}
