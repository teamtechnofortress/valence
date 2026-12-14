package com.technofortress.valence

import android.Manifest
import android.content.pm.PackageManager
import android.media.AudioManager
import android.media.ToneGenerator
import android.os.SystemClock
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLifecycleOwner
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.core.content.ContextCompat
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import com.google.zxing.ResultPoint
import com.journeyapps.barcodescanner.BarcodeCallback
import com.journeyapps.barcodescanner.BarcodeResult
import com.journeyapps.barcodescanner.DecoratedBarcodeView

/** The camera, reading barcodes until it is closed. A code held in view counts once: take it away to add another. */
@Composable
fun Scanner(onCode: (String) -> Unit) {
    val context = LocalContext.current
    var allowed by remember {
        mutableStateOf(ContextCompat.checkSelfPermission(context, Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED)
    }
    var refused by remember { mutableStateOf(false) }
    val ask = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) {
        allowed = it
        refused = !it
    }
    LaunchedEffect(Unit) { if (!allowed) ask.launch(Manifest.permission.CAMERA) }

    if (!allowed) {
        if (refused) ErrorText("Allow the camera in the phone's settings to scan barcodes.")
        return
    }

    val handler by rememberUpdatedState(onCode)
    val view = remember {
        var last = ""
        var at = 0L
        val tone = runCatching { ToneGenerator(AudioManager.STREAM_MUSIC, 70) }.getOrNull()
        DecoratedBarcodeView(context).apply {
            setStatusText("")
            decodeContinuous(object : BarcodeCallback {
                override fun barcodeResult(result: BarcodeResult) {
                    val now = SystemClock.elapsedRealtime()
                    val stillInView = result.text == last && now - at < 3_000
                    last = result.text
                    at = now
                    if (stillInView) return
                    tone?.startTone(ToneGenerator.TONE_PROP_BEEP, 120)
                    handler(result.text)
                }

                override fun possibleResultPoints(resultPoints: MutableList<ResultPoint>) {}
            })
        }
    }
    val owner = LocalLifecycleOwner.current
    DisposableEffect(owner) {
        val observer = LifecycleEventObserver { _, event ->
            if (event == Lifecycle.Event.ON_RESUME) view.resume()
            if (event == Lifecycle.Event.ON_PAUSE) view.pause()
        }
        owner.lifecycle.addObserver(observer)
        view.resume()
        onDispose {
            owner.lifecycle.removeObserver(observer)
            view.pause()
        }
    }
    AndroidView(factory = { view }, modifier = Modifier.fillMaxWidth().height(180.dp))
}
