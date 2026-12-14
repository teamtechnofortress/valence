package com.technofortress.valence

import android.content.ClipData
import android.content.Context
import android.content.Intent
import android.net.Uri
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.Image
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import androidx.core.content.FileProvider
import kotlinx.coroutines.launch
import org.json.JSONObject
import java.io.File

/** Hands the PDF to the phone's share sheet. */
private fun sharePdf(context: Context, name: String, bytes: ByteArray) {
    val folder = File(context.cacheDir, "shared").apply { mkdirs() }
    folder.listFiles()?.forEach { it.delete() } // only the one being shared is kept
    val file = File(folder, name.replace(Regex("[^A-Za-z0-9._-]+"), "-") + ".pdf").apply { writeBytes(bytes) }
    val address = FileProvider.getUriForFile(context, "${context.packageName}.files", file)
    val send = Intent(Intent.ACTION_SEND)
        .setType("application/pdf")
        .putExtra(Intent.EXTRA_STREAM, address)
        .putExtra(Intent.EXTRA_TEXT, name)
        .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
    send.clipData = ClipData.newRawUri(name, address)
    context.startActivity(Intent.createChooser(send, name))
}

private fun open(context: Context, address: String) {
    context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(address)))
}

/** A receipt or docket on screen, with Print. A receipt from Sales History can also be refunded. */
@Composable
fun SlipScreen(api: Api, printer: Printer, path: String, message: String = "", saleId: Int? = null, close: () -> Unit) {
    var slip by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var status by remember { mutableStateOf(message) }
    var attempt by remember { mutableStateOf(0) }
    var refunding by remember { mutableStateOf(false) }
    var printing by remember { mutableStateOf(false) }
    var sharing by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current

    BackHandler(onBack = close)
    LaunchedEffect(path, attempt) {
        error = null
        try {
            slip = api.getObject(path)
        } catch (e: ApiError) {
            error = e.message
        }
    }

    val loaded = slip
    if (loaded == null) {
        Column {
            OutlinedButton(onClick = close, modifier = Modifier.padding(12.dp)) { Text("Back") }
            Waiting(error) { attempt++ }
        }
        return
    }
    val picture = remember(loaded) { drawSlip(loaded) }

    Column(Modifier.fillMaxSize().padding(12.dp), horizontalAlignment = Alignment.CenterHorizontally) {
        if (status.isNotBlank()) Text(status)
        ErrorText(error)
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            OutlinedButton(onClick = close) { Text("Done") }
            Button(enabled = !printing, onClick = {
                printing = true
                error = null
                scope.launch {
                    try {
                        printer.print(picture)
                        status = "Sent to the printer."
                    } catch (e: ApiError) {
                        error = e.message
                    }
                    printing = false
                }
            }) { Text(if (printing) "Printing…" else "Print") }
            if (saleId != null && loaded.optBoolean("can_refund")) OutlinedButton(onClick = { refunding = true }) { Text("Refund") }
        }
        OutlinedButton(enabled = !sharing, onClick = {
            sharing = true
            error = null
            val name = (if ("docket" in path) "Docket " else "Receipt ") + loaded.text("title")
            scope.launch {
                try {
                    // The same PDF the website shares; the user picks WhatsApp and presses send.
                    sharePdf(context, name, api.download("$path/pdf"))
                } catch (e: ApiError) {
                    // A website that does not make the PDF yet still has the message.
                    val message = loaded.text("share_url")
                    if (e.status == 404 && message.isNotBlank()) open(context, message) else error = e.message
                } catch (e: Exception) {
                    error = "This phone could not share the PDF."
                }
                sharing = false
            }
        }) { Text(if (sharing) "Preparing PDF…" else "Share on WhatsApp") }
        Column(Modifier.verticalScroll(rememberScrollState()).padding(top = 12.dp)) {
            Image(picture.asImageBitmap(), contentDescription = loaded.text("title"), Modifier.widthIn(max = 420.dp).fillMaxWidth(), contentScale = ContentScale.FillWidth)
        }
    }

    if (refunding && saleId != null) {
        Refund(api, saleId, loaded, { refunding = false }) {
            refunding = false
            status = "Refunded. Stock has been restored."
            attempt++
        }
    }
}

@Composable
private fun Refund(api: Api, saleId: Int, slip: JSONObject, close: () -> Unit, done: () -> Unit) {
    val methods = slip.optJSONArray("refund_methods")?.strings().orEmpty()
    var method by remember { mutableStateOf(methods.firstOrNull().orEmpty()) }
    var reason by remember { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    FormDialog("Refund ${slip.text("title")}", "Refund the sale", close, busy, onConfirm = {
        busy = true
        scope.launch {
            try {
                val body = JSONObject().put("reason", reason)
                if (method.isNotBlank()) body.put("method", method)
                api.post("/sales/$saleId/refund", body)
                done()
            } catch (e: ApiError) {
                error = e.message
            }
            busy = false
        }
    }) {
        ErrorText(error)
        Text("The whole sale is refunded and the drinks go back to stock.")
        if (methods.isNotEmpty()) Choice("Money back by", methods, method) { method = methods[it] }
        Field("Reason", reason, { reason = it })
    }
}
