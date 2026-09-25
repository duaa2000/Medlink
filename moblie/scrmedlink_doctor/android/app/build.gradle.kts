plugins {
    id("com.android.application")
    id("kotlin-android")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
    // Firebase — يقرأ android/app/google-services.json ويولّد موارد FCM
    // (راجع docs/mobile/STAFF_APP_PUSH_NOTIFICATIONS.md §3.2).
    id("com.google.gms.google-services")
}

android {
    namespace = "com.medlink.secretary"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        // flutter_local_notifications يتطلبه (يستخدم واجهات Java 8 على
        // أندرويد الأقدم) — بدونه يفشل البناء عند checkDebugAarMetadata.
        isCoreLibraryDesugaringEnabled = true
        sourceCompatibility = JavaVersion.VERSION_11
        targetCompatibility = JavaVersion.VERSION_11
    }

    kotlinOptions {
        jvmTarget = JavaVersion.VERSION_11.toString()
    }

    defaultConfig {
        // مطابق لِما سجّله الفريق فعليًا في Firebase (google-services.json)
        // ولاصطلاح تطبيق المريض (com.medlink.patient) — راجع
        // docs/mobile/STAFF_APP_PUSH_NOTIFICATIONS.md §3.2 لسبب التغيير.
        applicationId = "com.medlink.secretary"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    buildTypes {
        release {
            // TODO: Add your own signing config for the release build.
            // Signing with the debug keys for now, so `flutter run --release` works.
            signingConfig = signingConfigs.getByName("debug")
        }
    }
}

flutter {
    source = "../.."
}

dependencies {
    // مطابق لإصدار تطبيق المريض — راجع isCoreLibraryDesugaringEnabled أعلاه.
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.4")
}
