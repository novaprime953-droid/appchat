# AppChat Flutter App

AppChat is the Flutter mobile client for a live voice chat and social room platform. It supports audio rooms, real-time chat, user profiles, gifts, non-redeemable wallet balances, recharge packages, VIP levels, Rocket levels, Firebase notifications, Google Sign-In, Agora RTC, and in-app purchases.

The marketplace build does not include cash withdrawals, payout accounts, or external redemption. Gifts and wallet balances are in-app value only.

## Required Configuration

- Configure the PHP API, Node.js Socket.IO server, MySQL database, Redis, HTTPS, and WSS proxy first.
- Run `flutterfire configure` for your own Firebase project to regenerate the placeholder `firebase.json` and `lib/firebase_options.dart`.
- Add your Firebase Android `google-services.json` and iOS `GoogleService-Info.plist`.
- Set your production API URL, API key, socket host, and socket port through `lib/config/appchat_config.dart` or `--dart-define` values.
- Configure Agora credentials in the backend so the app can receive valid room tokens.
- Configure Google Play and App Store in-app products in the backend recharge package records.
- Use the same unique identifier on Android and iOS. The included package uses `com.appchat.live` as the production identifier.

## Common Commands

```bash
flutter pub get
flutter run --dart-define=APPCHAT_API_BASE_URL=https://your-domain.com/ --dart-define=APPCHAT_API_KEY=CHANGE_ME_APPCHAT_API_KEY
flutter build appbundle --release --dart-define=APPCHAT_API_BASE_URL=https://your-domain.com/ --dart-define=APPCHAT_API_KEY=CHANGE_ME_APPCHAT_API_KEY
```

Review `../documentation/index.html` before release. It contains the full backend setup, purchase verification, Firebase, Agora, WebView fork, screenshots, and third-party service cost notes.
