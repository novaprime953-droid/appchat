AppChat Main File v1.0.0

This folder contains the buyer download source for AppChat.

Included:
- flutter_app: Flutter mobile application source.
- backend/php_api: PHP API and admin dashboard source.
- backend/node_server: Node.js Socket.IO real-time server source.
- database/appchat_clean_install.sql: single clean-install SQL file.
- documentation: local HTML documentation and quick README.
- changelog: marketplace changelog.
- license_information: third-party and asset licensing notes.

Public product name:
AppChat is used throughout the source and documentation. The default Android and iOS identifier is com.appchat.live; buyers must configure their own identifiers and service accounts before release.

Demo:
- Mobile app: use Google Sign-In.
- Demo APK URL: https://yoursoft.pro/appchat/download-apk.php
- Admin Dashboard: https://yoursoft.pro/appchat/public/admin/
- Admin credentials are not published. Use the private initial credentials supplied with your project copy and rotate them before deployment.

Required buyer configuration:
Firebase, Google Sign-In, Agora, Google Play service account, Google Play product IDs, Redis, MySQL, server/domain/SSL, API URL, Socket.IO URL, app branding, Android package name, release signing, and any optional storage/CDN/payment services.

Included starter content:
- 10 emojis, 5 profile frames, 5 entrance effects, 5 room backgrounds, 3 VIP levels, 3 Rocket levels, 20 Gifter levels, 20 Anchor levels, and 20 Charge levels.
- Seed media path: backend/php_api/public/uploads/appchat_seed_assets.
- SQL seed path: database/appchat_clean_install.sql.

Credential file locations:
- Flutter Android Firebase client file: flutter_app/android/app/google-services.json.
- Backend Firebase push credential: backend/php_api/secure/firebase-service-account.json or FIREBASE_SERVICE_ACCOUNT_JSON.
- Backend Google Play purchase credential: backend/php_api/secure/google-play-service-account.json or GOOGLE_PLAY_SERVICE_ACCOUNT_JSON.

Start with documentation/index.html.

Documentation update (22 September 2026): open documentation/index.html inside Main_File. Dedicated customization, backend-deployment, gamepix and third-party-services guides are included. The buyer pays all applicable third-party costs, including Agora and Firebase; these are not included in the item price.
