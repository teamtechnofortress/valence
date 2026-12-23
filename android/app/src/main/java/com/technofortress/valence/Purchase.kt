package com.technofortress.valence

import androidx.activity.compose.BackHandler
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
    var due by remember { mutableStateOf("") }
    var payment by remember { mutableStateOf("none") }
    var amount by remember { mutableStateOf("") }
    var method by remember { mutableStateOf("") }
    var fromTill by remember { mutableStateOf(false) }
    var code by remember { mutableStateOf("") }
    var picking by remember { mutableStateOf(false) }
    val lines = remember { mutableStateListOf<PurchaseLine>() }
    val scope = rememberCoroutineScope()

    BackHandler(onBack = close)

    LaunchedEffect(Unit) {
        try {
            val json = api.getObject("/purchases/options")
            options = json
            date = json.text("today")
            method = json.optJSONArray("methods")?.strings()?.firstOrNull().orEmpty()
        } catch (e: ApiError) {
            error = e.message
        }
    }

    val setup = options
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text("New purchase", Modifier.weight(1f), fontWeight = FontWeight.Bold, color = Brand.ink)
            TextButton(onClick = close) { Text("Cancel") }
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
                        Field("Quantity", line.qty, { line.qty = it }, Modifier.weight(1f), number = true)
                        Field("Cost each (₦)", line.cost, { line.cost = it }, Modifier.weight(1f), number = true)
                    }
                    if (setup.optBoolean("track_batches")) Field("Batch number", line.batch, { line.batch = it })
                    if (setup.optBoolean("track_expiry")) DateButton("Expiry date", line.expiry) { line.expiry = it }
                }
            }
        }
        OutlinedButton(onClick = { picking = true }, Modifier.fillMaxWidth()) { Text("+ Add product") }

        val total = lines.sumOf { (it.qty.toDoubleOrNull() ?: 0.0) * (it.cost.replace(",", "").toDoubleOrNull() ?: 0.0) }
        Figure("Total", "₦" + String.format(Locale.US, "%,.2f", total), true)

        val kinds = listOf("none" to "Not paid yet", "full" to "Paid in full", "partial" to "Part paid")
        Choice("Payment", kinds.map { it.second }, kinds.first { it.first == payment }.second) { payment = kinds[it].first }
        if (payment != "full") DateButton("Due date", due) { due = it }
        if (payment == "partial") Field("Amount paid (₦)", amount, { amount = it }, number = true)
        if (payment != "none") {
            val methods = setup.optJSONArray("methods")?.strings().orEmpty()
            Choice("Paid by", methods, method) { method = methods[it] }
            if (setup.optBoolean("has_till") && method == "Cash") {
                Row(Modifier.fillMaxWidth().clickable { fromTill = !fromTill }, verticalAlignment = Alignment.CenterVertically) {
                    Checkbox(fromTill, { fromTill = it })
                    Text("The cash came out of the till")
                }
            }
        }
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
            enabled = !busy && supplier != null && lines.isNotEmpty(),
            modifier = Modifier.fillMaxWidth(),
            onClick = {
                busy = true
                error = null
                scope.launch {
                    try {
                        val items = JSONArray()
                        lines.forEach {
                            val item = JSONObject().put("what", it.what).put("qty", it.qty).put("cost", it.cost)
                            if (it.batch.isNotBlank()) item.put("batch_no", it.batch)
                            if (it.expiry.isNotBlank()) item.put("expiry_date", it.expiry)
                            items.put(item)
                        }
                        // The token stays the same for this form, so a second tap is the same purchase.
                        val body = JSONObject().put("token", setup.text("token"))
                            .put("supplier_id", supplier!!.getInt("id")).put("invoice_no", invoiceNo)
                            .put("purchase_date", date).put("payment", payment).put("items", items)
                        if (due.isNotBlank() && payment != "full") body.put("due_date", due)
                        if (payment == "partial") body.put("amount", amount)
                        if (payment != "none") body.put("method", method).put("from_till", fromTill && method == "Cash")
                        if (code.isNotBlank()) body.put("auth_code", code)
                        api.post("/purchases", body)
                        saved()
                    } catch (e: ApiError) {
                        error = e.message
                    }
                    busy = false
                }
            },
        ) { Text(if (busy) "Saving…" else "Record purchase") }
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
