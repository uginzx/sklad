import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.plugin.compose")
}

// Экземпляр склада. Основной (учёт в 1С): пакет org.sklad.app, адрес сервера — -PskladServer=https://…
// Второй, для lsFusion: ./gradlew assembleRelease -Psklad=lsf — свой пакет (ставится рядом с основным, со своей
// базой и входом), свой сервер (-PskladLsfServer=https://…) и название «Склад lsF».
// Доска заданий у второго экземпляра может быть общей с основным (склад физически один): -PskladBoardServer=https://…
fun prop(name: String, def: String) = (project.findProperty(name) as String?)?.trim()?.takeIf { it.isNotEmpty() } ?: def
val instance = (project.findProperty("sklad") as String?)?.trim().orEmpty()
val instances = mapOf(
    "" to Triple("", prop("skladServer", "https://sklad.example.com"), "Склад"),
    "lsf" to Triple(".lsf", prop("skladLsfServer", "https://sklad-lsf.example.com"), "Склад lsF"),
)
val (idSuffix, serverUrl, appLabel) = instances[instance]
    ?: throw GradleException("Неизвестный экземпляр склада «$instance»: ${instances.keys.filter { it.isNotEmpty() }}")

android {
    namespace = "org.sklad.app"
    compileSdk = 36

    defaultConfig {
        applicationId = "org.sklad.app$idSuffix"
        minSdk = 26
        targetSdk = 36
        versionCode = 2
        versionName = "1.1.0"
        buildConfigField("String", "SERVER", "\"$serverUrl\"")
        buildConfigField("String", "INSTANCE", "\"$instance\"")
        // Название учётной системы в текстах приложения: несклоняемое («Передан в 1С» / «Передан в lsFusion»)
        buildConfigField("String", "ERP", "\"${if (instance == "lsf") "lsFusion" else "1С"}\"")
        // Доска заданий: пусто — на своём сервере
        buildConfigField("String", "BOARD_SERVER", "\"${if (instance == "lsf") prop("skladBoardServer", "") else ""}\"")
        manifestPlaceholders["appLabel"] = appLabel
        manifestPlaceholders["cleartext"] = "false"
    }

    signingConfigs {
        // Ключ подписи лежит вне репозитория: android/keystore.properties + файл .jks (см. README).
        val props = rootProject.file("keystore.properties")
        if (props.exists()) {
            val p = Properties().apply { props.inputStream().use { load(it) } }
            create("release") {
                storeFile = rootProject.file(p.getProperty("storeFile"))
                storePassword = p.getProperty("storePassword")
                keyAlias = p.getProperty("keyAlias")
                keyPassword = p.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        debug {
            // Отладка на эмуляторе с локальным сервером: ./gradlew assembleDebug -PskladServer=http://10.0.2.2:8088
            (project.findProperty("skladServer") as String?)?.let {
                buildConfigField("String", "SERVER", "\"$it\"")
                manifestPlaceholders["cleartext"] = "true"
            }
        }
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
            signingConfig = signingConfigs.findByName("release") ?: signingConfigs.getByName("debug")
        }
    }

    buildFeatures {
        compose = true
        buildConfig = true
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
}

// jvmTarget Kotlin берётся из compileOptions.targetCompatibility (встроенный Kotlin AGP 9).

dependencies {
    val composeBom = platform("androidx.compose:compose-bom:2025.01.00")
    implementation(composeBom)
    implementation("androidx.compose.ui:ui")
    implementation("androidx.compose.material3:material3")
    implementation("androidx.compose.material:material-icons-extended")
    implementation("androidx.activity:activity-compose:1.9.3")
    implementation("androidx.lifecycle:lifecycle-runtime-compose:2.8.7")
    implementation("androidx.lifecycle:lifecycle-process:2.8.7")
    implementation("androidx.work:work-runtime-ktx:2.9.1")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.9.0")

    val camera = "1.4.1"
    implementation("androidx.camera:camera-camera2:$camera")
    implementation("androidx.camera:camera-lifecycle:$camera")
    implementation("androidx.camera:camera-view:$camera")
    implementation("com.google.mlkit:barcode-scanning:17.3.0")
}
