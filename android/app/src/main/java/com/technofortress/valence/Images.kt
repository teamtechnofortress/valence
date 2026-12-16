package com.technofortress.valence

import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.util.LruCache
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Inventory2
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.net.HttpURLConnection
import java.net.URL

/** Pictures from the website, kept in memory so scrolling a list does not fetch them twice. */
private object PictureCache {
    private val kept = object : LruCache<String, Bitmap>(((Runtime.getRuntime().maxMemory() / 1024) / 8).toInt()) {
        override fun sizeOf(key: String, value: Bitmap) = value.byteCount / 1024
    }
    private val missing = HashSet<String>()

    suspend fun get(address: String): Bitmap? {
        kept.get(address)?.let { return it }
        if (address in missing) return null
        val bitmap = withContext(Dispatchers.IO) {
            runCatching {
                val connection = URL(address).openConnection() as HttpURLConnection
                connection.connectTimeout = 10_000
                connection.readTimeout = 15_000
                connection.inputStream.use { stream ->
                    val bytes = stream.readBytes()
                    val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
                    BitmapFactory.decodeByteArray(bytes, 0, bytes.size, bounds)
                    // Product photos are never shown larger than a few hundred pixels.
                    var sample = 1
                    while (bounds.outWidth / (sample * 2) >= 480) sample *= 2
                    BitmapFactory.decodeByteArray(bytes, 0, bytes.size, BitmapFactory.Options().apply { inSampleSize = sample })
                }
            }.getOrNull()
        }
        if (bitmap == null) missing.add(address) else kept.put(address, bitmap)
        return bitmap
    }
}

/** A product's picture, or a grey box with a crate icon when it has none. */
@Composable
fun ProductPicture(address: String?, modifier: Modifier = Modifier) {
    var bitmap by remember(address) { mutableStateOf<Bitmap?>(null) }
    LaunchedEffect(address) {
        if (!address.isNullOrBlank()) bitmap = PictureCache.get(address)
    }
    Box(
        modifier.clip(RoundedCornerShape(8.dp)).background(Color(0xFFF1F2F6)),
        contentAlignment = Alignment.Center,
    ) {
        val shown = bitmap
        if (shown != null) {
            Image(shown.asImageBitmap(), contentDescription = null, Modifier.fillMaxSize(), contentScale = ContentScale.Fit)
        } else {
            Icon(Icons.Filled.Inventory2, contentDescription = null, Modifier.fillMaxSize(0.5f), tint = Color(0xFFB4B9C6))
        }
    }
}

/** A chosen picture, decoded no larger than [longest] pixels on its long side. */
fun shrinkBitmap(context: android.content.Context, uri: android.net.Uri, longest: Int): Bitmap {
    val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
    context.contentResolver.openInputStream(uri)?.use { BitmapFactory.decodeStream(it, null, bounds) }
    var sample = 1
    while (maxOf(bounds.outWidth, bounds.outHeight) / (sample * 2) >= longest) sample *= 2
    val decoded = context.contentResolver.openInputStream(uri)?.use { BitmapFactory.decodeStream(it, null, BitmapFactory.Options().apply { inSampleSize = sample }) }
        ?: throw ApiError("That picture could not be read.")
    val scale = longest.toFloat() / maxOf(decoded.width, decoded.height)
    return if (scale >= 1f) decoded else Bitmap.createScaledBitmap(decoded, (decoded.width * scale).toInt(), (decoded.height * scale).toInt(), true)
}

/** The picture as a JPEG small enough for any mobile connection. */
fun shrinkPicture(context: android.content.Context, uri: android.net.Uri): ByteArray {
    val out = java.io.ByteArrayOutputStream()
    shrinkBitmap(context, uri, 1200).compress(Bitmap.CompressFormat.JPEG, 85, out)
    return out.toByteArray()
}
