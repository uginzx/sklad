# Приложение для Android

Kotlin и Jetpack Compose, minSdk 26 (Android 8+). Для сборки нужны JDK 25 с компилятором и Android SDK; путь к SDK указывается в `android/local.properties` (`sdk.dir=…`). Используются Gradle 9.9, Android Gradle Plugin 9.5 и Kotlin 2.4.

## Два варианта

| | «Склад» (1С) | «Склад lsF» (lsFusion) |
|---|---|---|
| сборка | `./gradlew assembleRelease -PskladServer=https://…` | `./gradlew assembleRelease -Psklad=lsf -PskladLsfServer=https://…` |
| пакет | `org.sklad.app` | `org.sklad.app.lsf` |
| учёт в текстах | «1С» | «lsFusion» |

- **Рядом на одном телефоне.** Варианты ставятся вместе, у каждого своя база и свой вход.
- **Общая доска заданий.** Склад физически один, поэтому доска у «Склада lsF» может быть общей с основным сервером: `-PskladBoardServer=https://…`.
- **Адрес сервера** зашивается при сборке: `BuildConfig.SERVER`.
- **Свой пакет.** Если нужен другой пакет, поменяйте `namespace` и `applicationId` в `app/build.gradle.kts`.

Сборка для отладки:

```bash
./gradlew assembleDebug
```

Строгий режим R8 выключен в `gradle.properties` (`android.r8.strictFullModeForKeepRules=false`): с ним ML Kit и WorkManager падают при запуске.

## Подпись

Создайте ключ один раз:

```bash
keytool -genkeypair -v -keystore keys/sklad-release.jks -alias sklad -keyalg RSA -keysize 4096 -validity 36500
```

Положите рядом `android/keystore.properties`:

```properties
storeFile=keys/sklad-release.jks
storePassword=…
keyAlias=sklad
keyPassword=…
```

Оба файла в git не кладутся. **Храните копию ключа:** без него телефоны не примут обновление, приложение придётся удалить и поставить заново. Отладочная сборка подписана другим ключом: если на телефоне стоит она, перед установкой релиза её нужно удалить.

## Выпуск и автообновление

1. Поднимите `versionCode` (и `versionName`) в `app/build.gradle.kts`.
2. Выпустите версию:

   ```bash
   SKLAD_HOST=user@host SKLAD_URL=https://sklad.example.com SKLAD_STORAGE=/var/www/sklad/storage SKLAD_OWNER=www-data \
     ./publish.sh "что нового"
   ```

   Для «Склада lsF» добавьте `SKLAD_INSTANCE=lsf`. Скрипт собирает подписанный релиз и по ssh кладёт на сервер `storage/app/sklad.apk` (или `sklad-lsf.apk`) и `version.json`, сначала APK, потом описание. Версию ниже уже выложенной выложить не даст.

Что происходит на телефоне:

- **Проверка обновлений.** Телефоны спрашивают `/api/app/version` при запуске и раз в 3 часа; в «Ещё» есть кнопка «Проверить обновления». Если есть новая версия, появляется плашка «Обновить».
- **Установка.** Приложение скачивает `/api/app/apk`, сверяет SHA-256 и ставит его через системный `PackageInstaller`.
- **Первый раз** Android попросит разрешить приложению устанавливать приложения. После первого самообновления приложение становится установщиком самого себя, и на Android 12+ обновления ставятся без подтверждения.
- **Первая установка** — по ссылке `https://<сервер>/api/app/apk`.

## Как устроено

- **Своя база.** У телефона своя SQLite (`data/Db.kt`): товары со штрихкодами, ячейки, размещения, заказы и очередь действий. Экраны читают только её.
- **Синхронизация** (`data/Repo.kt`). Сначала уходит очередь, потом приходят изменения после последней версии (`/api/sync?since=`). Неотправленные действия накладываются поверх пришедших данных, поэтому на экране ничего не «откатывается».
- **Когда.** Каждые 20 с, пока приложение открыто, сразу после каждого действия и в фоне раз в 15 минут через WorkManager.
- **Сканирование.**
  - Камерой — ML Kit.
  - Аппаратным сканером в режиме клавиатуры — быстрые символы и Enter (`MainActivity.dispatchKeyEvent`).
- **Фото** снимаются системной камерой: с её зумом, фокусом и HDR. Перед отправкой снимок поворачивается по EXIF и уменьшается.
