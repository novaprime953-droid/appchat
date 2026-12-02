# Recharge / withdrawal agencies

For an existing installation, apply database/migrations/013_recharge_agencies.sql to the configured database before deploying the updated API. It is safe to rerun. Fresh schema exports already include it. No existing family agency records or balances are converted.

Admin: Recharge / Withdrawal Agencies (transactions.view; changes require transactions.manage). Create an agency with its owner user ID, name, country calling code, national phone number without the local leading zero, and an image URL or upload. Each user can own one cash agency. Editing ownership updates both users' links; balances and logs stay with the agency. Hold hides it from new selection while the owner can finish existing requests.

Send Coins adds only to agency coins. Send USD records an external payment already made and subtracts from agency USD. Per-agency logs include signed amounts, actors, recipients, withdrawal IDs, and balances after each operation. Payment forms and app transfers carry idempotency keys.

The app Settings entry uses users.recharge_agency_id. cash/charge_agency lists only recharge_agencies. Withdrawal forms accept this agency's numeric ID; the shared agency selector returns it for withdrawals and opens its stored WhatsApp number for recharge.

Requests remain in recharge_requests with a separate recharge_agency_id. wallet_transactions stores a linked pending withdrawal_request row with zero balance delta, agency ID (NULL for direct withdrawals), and withdrawal_request_id. As with existing withdrawals, the user's dollars are checked at creation and deducted only on completion. Agency delivery atomically deducts the requesting user's dollars, completes the request and ledger, and credits agency USD once. Direct admin approval is blocked for agency requests; admin rejection remains available. No agency operation debits the owner's personal wallet.

API actions (authenticated): cash/agency_dashboard; cash/agency_send_coins with recipient_id, coins, operation_key; cash/agency_deliver with request_id. All ownership checks use the authenticated uid and current database ownership, not a posted agency ID.

Validation: php tests/recharge_agency_test.php uses a disposable test database on an isolated loopback MariaDB at port 3319 (never port 3306). Flutter: flutter test test/recharge_agency_model_test.dart.
