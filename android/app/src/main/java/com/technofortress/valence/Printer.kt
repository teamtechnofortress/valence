package com.technofortress.valence

import android.annotation.SuppressLint
import android.bluetooth.BluetoothManager
import android.content.Context
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.DashPathEffect
import android.graphics.Paint
import android.graphics.Typeface
import android.text.Layout
import android.text.StaticLayout
import android.text.TextPaint
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import org.json.JSONObject
import java.io.ByteArrayOutputStream
import java.io.OutputStream
import java.net.InetSocketAddress
import java.net.Socket
import java.util.UUID

/**
 * Draws a receipt or docket as a picture the width of the paper. The screen shows this picture and
 * the printer receives it, so the ₦ sign and the layout come out the same on any thermal printer.
 */
fun drawSlip(slip: JSONObject): Bitmap {
    val width = if (slip.optInt("paper", 80) == 58) 384 else 576
    val size = if (width == 384) 22f else 25f
    val pieces = mutableListOf<Pair<Int, (Canvas) -> Unit>>()

    fun paint(textSize: Float, bold: Boolean) = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
        color = Color.BLACK
        this.textSize = textSize
        typeface = if (bold) Typeface.DEFAULT_BOLD else Typeface.DEFAULT
    }

    fun layout(text: String, textPaint: TextPaint, room: Int, align: Layout.Alignment) =
        StaticLayout.Builder.obtain(text, 0, text.length, textPaint, room).setAlignment(align).build()

    for (row in slip.list("rows")) {
        val kind = row.text("kind")
        val left = row.text("left")
        val right = row.text("right")
        if (kind == "rule") {
            pieces += 20 to { canvas: Canvas ->
                val dashes = Paint().apply {
                    color = Color.BLACK
                    style = Paint.Style.STROKE
                    strokeWidth = 2f
                    pathEffect = DashPathEffect(floatArrayOf(8f, 6f), 0f)
                }
                canvas.drawLine(0f, 10f, width.toFloat(), 10f, dashes)
            }
            continue
        }
        val textPaint = paint(
            when (kind) { "title" -> size * 1.4f; "total" -> size * 1.15f; else -> size },
            kind == "title" || kind == "total" || kind == "strong",
        )
        val centred = kind == "center" || kind == "title" || kind == "strong"
        val rightWidth = if (right.isEmpty()) 0 else textPaint.measureText(right).toInt() + 2
        val words = layout(
            left, textPaint, maxOf(width / 3, width - rightWidth - if (right.isEmpty()) 0 else 12),
            if (centred) Layout.Alignment.ALIGN_CENTER else Layout.Alignment.ALIGN_NORMAL,
        )
        pieces += words.height + 4 to { canvas: Canvas ->
            words.draw(canvas)
            if (right.isNotEmpty()) canvas.drawText(right, (width - rightWidth).toFloat(), words.getLineBaseline(0).toFloat(), textPaint)
        }
    }

    val bitmap = Bitmap.createBitmap(width, pieces.sumOf { it.first } + 16, Bitmap.Config.ARGB_8888)
    val canvas = Canvas(bitmap)
    canvas.drawColor(Color.WHITE)
    var top = 8
    for ((height, draw) in pieces) {
        canvas.save()
        canvas.translate(0f, top.toFloat())
        draw(canvas)
        canvas.restore()
        top += height
    }
    return bitmap
}

/** ESC/POS: reset, the picture in bands of dots, feed and cut. */
fun escPos(width: Int, height: Int, isBlack: (Int, Int) -> Boolean): ByteArray {
    val out = ByteArrayOutputStream()
    out.write(byteArrayOf(0x1B, 0x40))
    val bytesPerRow = (width + 7) / 8
    var top = 0
    while (top < height) {
        val rows = minOf(128, height - top)
        out.write(byteArrayOf(0x1D, 0x76, 0x30, 0, (bytesPerRow % 256).toByte(), (bytesPerRow / 256).toByte(), (rows % 256).toByte(), (rows / 256).toByte()))
        for (y in top until top + rows) {
            for (column in 0 until bytesPerRow) {
                var value = 0
                for (bit in 0 until 8) {
                    val x = column * 8 + bit
                    if (x < width && isBlack(x, y)) value = value or (0x80 shr bit)
                }
                out.write(value)
            }
        }
        top += rows
    }
    out.write(byteArrayOf(0x1B, 0x64, 4, 0x1D, 0x56, 0x42, 0))
    return out.toByteArray()
}

/** The printer this phone uses: "network" (address on the shop Wi-Fi) or "bluetooth" (a paired device). */
class Printer(private val context: Context) {
    private val prefs = context.getSharedPreferences("printer", Context.MODE_PRIVATE)

    var kind: String
        get() = prefs.getString("kind", "network")!!
        set(value) = prefs.edit().putString("kind", value).apply()

    var address: String
        get() = prefs.getString("address", "")!!
        set(value) = prefs.edit().putString("address", value.trim()).apply()

    /** Paired devices, as name to hardware address. The Bluetooth permission must already be granted. */
    @SuppressLint("MissingPermission")
    fun paired(): List<Pair<String, String>> {
        val adapter = (context.getSystemService(Context.BLUETOOTH_SERVICE) as BluetoothManager).adapter ?: return emptyList()
        return adapter.bondedDevices.map { (it.name ?: it.address) to it.address }
    }

    suspend fun print(slip: Bitmap) = withContext(Dispatchers.IO) {
        if (address.isBlank()) throw ApiError("Choose a printer first, under More ▸ Printer.")
        val data = escPos(slip.width, slip.height) { x, y ->
            val pixel = slip.getPixel(x, y)
            Color.red(pixel) * 3 + Color.green(pixel) * 6 + Color.blue(pixel) < 1400
        }
        try {
            if (kind == "bluetooth") bluetooth(data) else network(data)
        } catch (e: SecurityException) {
            throw ApiError("Allow the app to use Bluetooth, under More ▸ Printer.")
        } catch (e: Exception) {
            throw ApiError("The printer did not answer. Check it is on and ${if (kind == "bluetooth") "paired" else "on the same Wi-Fi"}.")
        }
    }

    private fun network(data: ByteArray) {
        val parts = address.split(":")
        Socket().use { socket ->
            socket.connect(InetSocketAddress(parts[0], parts.getOrNull(1)?.toIntOrNull() ?: 9100), 8_000)
            send(socket.getOutputStream(), data)
        }
    }

    @SuppressLint("MissingPermission")
    private fun bluetooth(data: ByteArray) {
        val adapter = (context.getSystemService(Context.BLUETOOTH_SERVICE) as BluetoothManager).adapter
        // The standard "serial port" service that receipt printers offer.
        val socket = adapter.getRemoteDevice(address).createRfcommSocketToServiceRecord(UUID.fromString("00001101-0000-1000-8000-00805F9B34FB"))
        socket.use {
            it.connect()
            send(it.outputStream, data)
            Thread.sleep(800) // closing at once can cut off the end of the receipt
        }
    }

    private fun send(stream: OutputStream, data: ByteArray) {
        stream.write(data)
        stream.flush()
    }
}
