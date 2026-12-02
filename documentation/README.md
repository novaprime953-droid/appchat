# AppChat Documentation Quick Start

Open `index.html` in a browser for the complete local documentation.

- [Customization](customization.html): name, identifiers, colors, logo, icon and splash screens.
- [Production deployment](backend-deployment.html): Nginx, PHP-FPM, HTTPS/WSS, explicit Node environment loading and PM2.
- [GamePix games](gamepix.html): publisher SID, categories, blocking, API and device checks.
- [Third-party costs](third-party-services.html): the buyer pays all applicable charges, including Agora and Firebase; these are not included in the item price.

## Developer and Operator Guides

- [PHP API](api-reference.html): 110 endpoint entries, headers, inputs, responses and errors.
- [Socket.IO](socket-events.html): event directions, payloads and reconnect behavior.
- [Flutter configuration](configuration.html): all five keys, types, defaults and requirements.
- [iOS release](ios-release.html): Xcode, signing, provisioning and App Store Connect.
- [Admin permissions](admin-permissions.html): moderator role and access-denial checks.
- [Operations and troubleshooting](operations.html): background tasks, errors, diagnosis and recovery.
- [WebView maintenance](webview-maintenance.html): current dependency and historical fork.
- [Visual walkthroughs](visual-walkthroughs.html): six actual admin captures; mobile captures still pending.

All pages work offline. API examples use fictional data and abbreviated nested resources. GamePix is included and documented separately from the non-game API catalogue. Online services and external links require internet access.

## Demo Information

Mobile demo APK URL: `https://yoursoft.pro/appchat/download-apk.php`

Mobile application testing: use **Sign in with Google**. No public mobile email/password demo account is provided.

Admin Dashboard: `https://yoursoft.pro/appchat/public/admin/`

Admin credentials are not published. Use the private initial credentials supplied with your project copy and rotate them before deployment.

## Main Setup Order

1. Create the MySQL database and import `../database/appchat_clean_install.sql`.
2. Upload and configure `../backend/php_api`.
3. Configure Redis.
4. Upload and run `../backend/node_server/s1.js` with PM2.
5. Configure the Flutter app in `../flutter_app/lib/config/appchat_config.dart` or with `--dart-define` values.
6. Add Firebase client files and Google Sign-In fingerprints.
7. Configure Agora, Google Play purchase verification, and Apple receipt verification.
8. Change branding, package name, icons, splash screen, and signing files.
9. Build and test Android, then follow `ios-release.html` on a Mac for iOS.

## Quick Start for Non-Technical Buyers

1. Import the SQL database first.
2. Configure PHP `.env` and confirm the API responds.
3. Start the Node.js Socket.IO server.
4. Add Firebase, Agora, Google Play, and Apple App Store credentials.
5. Update the Flutter app URLs and bundle/package identifiers.
6. Test login, room joining, non-redeemable wallet balances, and purchases before publishing.

## Included Starter Content

- 10 emojis.
- 5 profile frames.
- 5 entrance effects.
- 5 room backgrounds.
- 3 VIP levels.
- 3 Rocket levels.
- 20 Gifter levels.
- 20 Anchor levels.
- 20 Charge levels.

The matching seed media is included in `../backend/php_api/public/uploads/appchat_seed_assets`, and the matching records are included in `../database/appchat_clean_install.sql`.

## Google and Firebase Files

- Flutter Android `google-services.json`: Firebase Android client configuration for the mobile app only. Place it in `../flutter_app/android/app/google-services.json`.
- Firebase Admin service account JSON: private backend credential for Firebase Cloud Messaging push notifications. Download it from Firebase Console > Project settings > Service accounts > Firebase Admin SDK > Generate new private key. Rename the downloaded JSON to `firebase-service-account.json` and place it at `../backend/php_api/secure/firebase-service-account.json`, or set `FIREBASE_SERVICE_ACCOUNT_JSON` to a custom absolute path. Set `FIREBASE_PROJECT_ID` unless relying on the JSON `project_id`.
- Google Play service account JSON: private backend credential for Google Play in-app purchase verification. Create it in Google Cloud Console > IAM & Admin > Service Accounts, enable the Google Play Developer API, invite/authorize the service account email in Google Play Console > Users and permissions, then generate a JSON key. Rename the downloaded JSON to `google-play-service-account.json` and place it at `../backend/php_api/secure/google-play-service-account.json`, or set `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` to a custom absolute path. Set `GOOGLE_PLAY_PACKAGE_NAME` to the Play Console package name.
- Apple in-app purchases: create consumable products in App Store Connect that match the backend `ios_product_id` values. The PHP backend verifies App Store receipts before crediting users. Set `APPLE_SHARED_SECRET` in the PHP `.env` if your Apple receipt flow requires the app-specific shared secret.

These are three different files. Use the buyer's own Firebase and Google Play projects, do not reuse demo credentials, and do not include real private service-account JSON files in public packages.

The source and documentation use AppChat branding, the `APPCHAT_` Flutter configuration prefix, and `com.appchat.live` as the default application identifier.

## Local WebView Plugin Fork

The buyer package has no local WebView fork or path override. Its lockfile resolves hosted `webview_flutter_android` 4.12.0. See `webview-maintenance.html` for historical bridge details and upgrade checks. GamePix uses the hosted WebView plugin and does not require the historical custom bridge.

## Third-Party Service Costs

Agora, Firebase, GamePix (where applicable), Bunny.net, Google Play, Apple App Store, hosting, domains, SSL, Redis hosting, and other external services may charge usage, account, review, or overage fees. Those costs are the buyer's responsibility and are not included in the CodeCanyon purchase.

## Monetization and Compliance

The included marketplace build credits only non-redeemable in-app balances such as coins and diamonds. Live gifts, wallet credits, VIP access, store items, and room rewards are digital app features only.

Legacy withdrawal/account handlers remain in the current source and are documented separately in the API reference. Do not describe them as technically disabled; they are not the store recharge flow or an included external payout service.

## Screenshots

The visual guide includes actual captures of agencies, agency details, roles, reports, rooms and room details. Existing promotional mobile compositions do not replace the still-needed actual gift/recharge/store/VIP device captures. See `visual-walkthroughs.html` for the capture checklist.
