<?php

namespace App\Admin;

use App\Services\RechargeAgencyService;

trait RechargeAgencyPanel
{
    private function renderRechargeAgencies(): string
    {
        $this->auth->require('transactions.view');
        [$page, $limit, $offset] = $this->repo->paginateParams();
        $selected = (int) ($_GET['id'] ?? 0);
        $agency = $selected ? $this->repo->fetchOne('SELECT * FROM recharge_agencies WHERE id=?', [$selected]) : null;
        $rows = $this->repo->fetchAll("SELECT * FROM recharge_agencies ORDER BY id DESC LIMIT $limit OFFSET $offset");
        ob_start();
        if ($this->auth->can('transactions.manage')) {
            echo '<div class="panel"><h2>' . ($agency ? 'Edit agency #' . $selected : 'Create agency') . '</h2><form method="post" enctype="multipart/form-data" class="form-grid">' . $this->csrf() . '<input type="hidden" name="action" value="recharge_agency.save"><input type="hidden" name="id" value="' . ($agency ? $selected : 0) . '">';
            foreach (['uid' => 'Owner user ID', 'name' => 'Agency name', 'country_code' => 'Country calling code', 'phone' => 'Phone', 'image' => 'Image'] as $field => $label) {
                echo '<div class="form-field">' . $this->labelWithHelp($field, 'recharge_agencies', $label) . $this->managedInput($field, (string) ($agency[$field] ?? ''), 'recharge_agencies') . '</div>';
            }
            echo '<label>' . $this->labelWithHelp('state', 'recharge_agencies', 'State') . '<select name="state"><option value="9"' . (($agency['state'] ?? 9) == 9 ? ' selected' : '') . '>Active</option><option value="3"' . (($agency['state'] ?? 9) == 3 ? ' selected' : '') . '>Hold</option></select></label><button>Save agency</button></form><a href="?page=recharge_agencies">Create another agency</a></div>';
            if ($agency) {
                echo '<div class="panel"><h2>Payments for ' . $this->h($agency['name']) . '</h2><p>Coins: ' . $this->h((string) $agency['coins_balance']) . ' · USD: ' . $this->h((string) $agency['usd_balance']) . '</p>';
                foreach (['admin_coins' => 'Send Coins', 'admin_usd' => 'Send USD'] as $type => $label) {
                    echo '<form method="post" class="inline-actions">' . $this->csrf() . '<input type="hidden" name="action" value="recharge_agency.payment"><input type="hidden" name="id" value="' . $selected . '"><input type="hidden" name="type" value="' . $type . '"><input type="hidden" name="operation_key" value="' . bin2hex(random_bytes(20)) . '"><label>' . $this->labelWithHelp($type, 'recharge_agencies', $label) . '<input required type="number" name="amount" min="' . ($type === 'admin_coins' ? '1' : '0.01') . '" step="' . ($type === 'admin_coins' ? '1' : '0.01') . '"></label><button>' . $label . '</button></form>';
                }
                echo '</div>';
            }
        }
        echo '<div class="panel"><h2>Recharge / Withdrawal Agencies</h2><p>Each agency has its own coins and USD balances. These balances are separate from its owner’s personal wallet.</p><table><thead><tr><th>ID</th><th>Image</th><th>Name</th><th>Owner UID</th><th>Phone</th><th>Coins</th><th>USD</th><th>State</th><th></th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td>' . (int) $row['id'] . '</td><td><img width="48" height="48" style="object-fit:cover" src="' . $this->h($row['image']) . '" alt=""></td><td>' . $this->h($row['name']) . '</td><td>' . (int) $row['uid'] . '</td><td>' . $this->h('+' . $row['country_code'] . $row['phone']) . '</td><td>' . $this->h((string) $row['coins_balance']) . '</td><td>' . $this->h((string) $row['usd_balance']) . '</td><td>' . $this->stateBadge((int) $row['state']) . '</td><td><a class="button" href="?page=recharge_agencies&amp;id=' . (int) $row['id'] . '">Manage / Log</a></td></tr>';
        }
        echo '</tbody></table></div>' . $this->pager('recharge_agencies', $page, $limit, []);
        if ($agency) {
            $logPage = max(1, (int) ($_GET['log_page'] ?? 1));
            $logOffset = ($logPage - 1) * 50;
            $logs = $this->repo->fetchAll("SELECT * FROM recharge_agency_logs WHERE agency_id=? ORDER BY id DESC LIMIT 50 OFFSET $logOffset", [$selected]);
            echo '<div class="panel"><h2>Agency transfer and payment log</h2><table><thead><tr><th>ID</th><th>Operation</th><th>Amount</th><th>Actor ID</th><th>Recipient UID</th><th>Withdrawal</th><th>Coins after</th><th>USD after</th><th>Date</th></tr></thead><tbody>';
            foreach ($logs as $log) {
                echo '<tr>';
                foreach (['id', 'type', 'amount', 'actor_id', 'target_uid', 'withdrawal_request_id', 'coins_balance', 'usd_balance', 'created_at'] as $field) {
                    $value = $field === 'type' ? match ($log['type']) {
                        'admin_coins' => 'Admin coins credit',
                        'admin_usd' => 'USD settlement',
                        'user_coins' => 'Coins sent to user',
                        'withdrawal_delivered' => 'Withdrawal delivered',
                        default => $log['type'],
                    } : ($log[$field] ?? '');
                    echo '<td>' . $this->h((string) $value) . ($field === 'amount' ? ' ' . $this->h($log['currency']) : '') . '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table><p>Actor is an administrator for admin_* operations; otherwise a user.</p>';
            if ($logPage > 1) echo '<a href="?page=recharge_agencies&amp;id=' . $selected . '&amp;log_page=' . ($logPage - 1) . '">Previous</a> ';
            if (count($logs) === 50) echo '<a href="?page=recharge_agencies&amp;id=' . $selected . '&amp;log_page=' . ($logPage + 1) . '">Next</a>';
            echo '</div>';
        }
        return (string) ob_get_clean();
    }

    private function saveRechargeAgency(): void
    {
        $this->auth->require('transactions.manage');
        $fields = $this->applyUploads($_POST, ['image']);
        try {
            $result = (new RechargeAgencyService($this->repo->pdo()))->save($fields);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($this->rechargeAgencyErrorText($e));
        }
        $this->repo->invalidateUserCache($result['uids']);
        $this->auth->log('recharge_agency.save', 'transactions.manage', 'recharge_agency', $result['id']);
        $this->redirect('recharge_agencies', ['id' => $result['id']]);
    }

    private function payRechargeAgency(): void
    {
        $this->auth->require('transactions.manage');
        $id = (int) ($_POST['id'] ?? 0);
        try {
            (new RechargeAgencyService($this->repo->pdo()))->adminPayment($id, (int) $this->auth->current()['id'], (string) ($_POST['type'] ?? ''), $_POST['amount'] ?? '', (string) ($_POST['operation_key'] ?? ''));
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($this->rechargeAgencyErrorText($e));
        }
        $this->auth->log('recharge_agency.payment', 'transactions.manage', 'recharge_agency', $id, ['type' => $_POST['type'], 'amount' => $_POST['amount']]);
        $this->redirect('recharge_agencies', ['id' => $id]);
    }

    private function rechargeAgencyErrorText(\RuntimeException $error): string
    {
        if ($error instanceof \PDOException) return 'Unable to save the agency operation. Check the details and try again.';
        return match ($error->getMessage()) {
            'no_user' => 'Owner user not found.',
            'invalid_amount' => 'Enter a valid positive amount.',
            'agency_not_found' => 'Agency not found.',
            'not_enough_agency_usd' => 'Insufficient agency USD balance.',
            'operation_conflict' => 'This payment request was already used with different details.',
            'invalid_operation_key', 'invalid_operation' => 'Invalid agency payment request.',
            default => $error->getMessage(),
        };
    }
}
