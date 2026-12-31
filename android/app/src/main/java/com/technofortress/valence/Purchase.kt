package com.technofortress.valence

import androidx.activity.compose.BackHandler
import androidx.compose.ui.platform.LocalContext
import androidx.activity.result.contract.ActivityResultContracts
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Checkbox
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject
import java.util.Locale

private class PurchaseLine(val what: String, val label: String, cost: String) {
    var qty by mutableStateOf("1")
    var cost by mutableStateOf(cost)
    var batch by mutableStateOf("")
    var expiry by mutableStateOf("")
    var received by mutableStateOf("")
    var promo by mutableStateOf("")
    var excise by mutableStateOf("")
}

private fun hundredths(text: String) = Math.round((text.replace(",", "").trim().toDoubleOrNull() ?: 0.0) * 100)

private fun thousandths(text: String) = Math.round((text.replace(",", "").trim().toDoubleOrNull() ?: 0.0) * 1000)

private fun count(milli: Long) = java.text.DecimalFormat("#,##0.###", java.text.DecimalFormatSymbols(Locale.US)).format(milli / 1000.0)

/** Price times quantity, rounded to the kobo as the server does it. */
private fun times(kobo: Long, milli: Long) = (kobo * milli + 500) / 1000

private fun PurchaseLine.net() = maxOf(0L, hundredths(cost) - hundredths(promo))

/** Our records: only what really arrived. Money is not entered here; the purchase is saved as paid. */
@Composable
private fun PurchaseTotal(lines: List<PurchaseLine>) {
    val arrived = lines.sumOf { if (it.received.isBlank()) thousandths(it.qty) else thousandths(it.received) }
    Panel {
        Column(Modifier.padding(12.dp)) {
            Text("OUR RECORDS", fontWeight = FontWeight.Bold, color = Brand.ink)
            Figure("Total Qty Rcvd", count(arrived), true)
        }
    }
}

/** Recording goods bought from a supplier. The server adds the stock and works out what is owed. */
@Composable
fun NewPurchase(api: Api, close: () -> Unit, saved: () -> Unit) {
    var options by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var notice by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    var supplier by remember { mutableStateOf<JSONObject?>(null) }
    var invoiceNo by remember { mutableStateOf("") }
    var date by remember { mutableStateOf("") }
    var notes by remember { mutableStateOf("") }
    val files = remember { mutableStateListOf<android.net.Uri>() }
    var recorded by remember { mutableStateOf<Int?>(null) }
    var sent by remember { mutableStateOf(0) }
    val context = LocalContext.current
    val chooser = rememberLauncherForActivityResult(ActivityResultContracts.GetMultipleContents()) { chosen ->
        files.addAll(chosen.filterNot { it in files }.take(10 - files.size))
    }
    var code by remember { mutableStateOf("") }
    var picking by remember { mutableStateOf(false) }
    val lines = remember { mutableStateListOf<PurchaseLine>() }
    val scope = rememberCoroutineScope()

    // Once the purchase is saved, leaving must refresh the list behind.
    fun leave() = if (recorded == null) close() else saved()

    BackHandler(onBack = ::leave)

    LaunchedEffect(Unit) {
        try {
            val json = api.getObject("/purchases/options")
            options = json
            date = json.text("today")
        } catch (e: ApiError) {
            error = e.message
        }
    }

    val setup = options
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text("New purchase", Modifier.weight(1f), fontWeight = FontWeight.Bold, color = Brand.ink)
            TextButton(onClick = ::leave) { Text(if (recorded == null) "Cancel" else "Close") }
        }
        if (setup == null) {
            ErrorText(error)
            if (error == null) CircularProgressIndicator()
            return@Column
        }

        val suppliers = setup.list("suppliers")
        if (suppliers.isEmpty()) Note("There are no suppliers yet. Add one on the website first.")
        Choice("Supplier", suppliers.map { it.text("name") }, supplier?.text("name") ?: "Choose") { supplier = suppliers[it] }
        Field("Supplier's invoice number", invoiceNo, { invoiceNo = it })
        DateButton("Purchase date", date) { date = it }

        lines.forEach { line ->
            Panel {
                Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text(line.label, Modifier.weight(1f), fontWeight = FontWeight.SemiBold, color = Brand.ink)
                        TextButton(onClick = { lines.remove(line) }) { Text("Remove") }
                    }
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        Field("Qty Inv.", line.qty, { line.qty = it }, Modifier.weight(1f), number = true)
                        Field("Qty Rcvd", line.received, { line.received = it }, Modifier.weight(1f), number = true)
                    }
                    if (setup.optBoolean("track_batches")) Field("Batch number", line.batch, { line.batch = it })
                    if (setup.optBoolean("track_expiry")) DateButton(if (setup.optBoolean("require_expiry")) "Expiry date *" else "Expiry date", line.expiry) { line.expiry = it }
                }
            }
        }
        OutlinedButton(onClick = { picking = true }, Modifier.fillMaxWidth()) { Text("+ Add product") }

        PurchaseTotal(lines)

        Text("Supplier's invoice (photo or PDF)", fontWeight = FontWeight.SemiBold, color = Brand.ink)
        files.toList().forEachIndexed { index, file ->
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text("File ${index + 1}" + if (context.contentResolver.getType(file) == "application/pdf") " (PDF)" else " (photo)", Modifier.weight(1f))
                if (recorded == null) TextButton(onClick = { files.remove(file) }) { Text("Remove") }
            }
        }
        OutlinedButton(onClick = { chooser.launch("*/*") }, Modifier.fillMaxWidth()) { Text("Choose photo or PDF") }
        Field("Notes", notes, { notes = it })

        if (setup.optBoolean("needs_code")) {
            TextButton(onClick = {
                scope.launch {
                    try {
                        notice = api.post("/purchases/authorization-code").text("message")
                    } catch (e: ApiError) {
                        error = e.message
                    }
                }
            }) { Text("Email me an authorization code") }
            notice?.let { Note(it) }
            Field("Authorization code", code, { code = it }, number = true)
        }

        ErrorText(error)
        Button(
            enabled = !busy && (recorded != null || (supplier != null && lines.isNotEmpty())),
            modifier = Modifier.fillMaxWidth(),
            onClick = {
                busy = true
                error = null
                scope.launch {
                    try {
                        // Recorded once; a second tap after a failed upload only sends the files left.
                        if (recorded == null) {
                            val items = JSONArray()
                            lines.forEach {
                                val item = JSONObject().put("what", it.what).put("qty", it.qty).put("cost", it.cost)
                                    .put("received", it.received).put("promo", it.promo).put("excise", it.excise)
                                if (it.batch.isNotBlank()) item.put("batch_no", it.batch)
                                if (it.expiry.isNotBlank()) item.put("expiry_date", it.expiry)
                                items.put(item)
                            }
                            // The token stays the same for this form, so a second tap is the same purchase.
                            val body = JSONObject().put("token", setup.text("token"))
                                .put("supplier_id", supplier!!.getInt("id")).put("invoice_no", invoiceNo)
                                .put("purchase_date", date).put("payment", "paid").put("items", items)
                                .put("tax_rate", setup.text("vat")).put("notes", notes)
                            if (code.isNotBlank()) body.put("auth_code", code)
                            recorded = api.post("/purchases", body).getInt("id")
                        }
                        while (sent < files.size) {
                            val file = files[sent]
                            val pdf = context.contentResolver.getType(file) == "application/pdf"
                            val bytes = if (pdf) {
                                context.contentResolver.openInputStream(file)?.use { it.readBytes() } ?: throw ApiError("That file could not be read.")
                            } else {
                                // Larger than a product picture, so the print on the invoice stays readable.
                                val out = java.io.ByteArrayOutputStream()
                                shrinkBitmap(context, file, 2000).compress(android.graphics.Bitmap.CompressFormat.JPEG, 85, out)
                                out.toByteArray()
                            }
                            api.upload("/purchases/$recorded/files", "invoice_files[]", bytes, if (pdf) "invoice.pdf" else "invoice.jpg", if (pdf) "application/pdf" else "image/jpeg")
                            sent++
                        }
                        saved()
                    } catch (e: ApiError) {
                        error = if (recorded == null) e.message else "The purchase was saved and the stock added, but a file did not upload: ${e.message}"
                    }
                    busy = false
                }
            },
        ) { Text(if (busy) "Saving…" else if (recorded != null) "Try the upload again" else "Record purchase") }
    }

    if (picking && setup != null) {
        var search by remember { mutableStateOf("") }
        FormDialog("Add product", "Done", { picking = false }, onConfirm = { picking = false }) {
            Field("Search", search, { search = it })
            setup.list("items").filter { it.text("label").contains(search, ignoreCase = true) }.take(40).forEach { item ->
                Text(
                    item.text("label") + " · " + item.text("cost"),
                    Modifier.fillMaxWidth().clickable {
                        val kobo = item.optLong("cost_kobo")
                        lines.add(PurchaseLine(item.text("what"), item.text("label"), String.format(Locale.US, "%.2f", kobo / 100.0)))
                        picking = false
                    }.padding(vertical = 10.dp),
                )
            }
        }
    }
}
