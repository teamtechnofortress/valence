package com.technofortress.valence

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Close
import androidx.compose.material3.Button
import androidx.compose.material3.FilterChip
import androidx.compose.material3.FilterChipDefaults
import androidx.compose.material3.FloatingActionButton
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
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
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject

private fun stateColour(state: String): Color = when (state) {
    "Paid" -> Brand.good
    "Overdue" -> Brand.bad
    "Unpaid", "Part paid" -> Color(0xFFF57C00)
    else -> Brand.muted
}

@Composable
private fun Badge(state: String) {
    Text(
        state, Modifier.background(stateColour(state).copy(alpha = 0.14f), RoundedCornerShape(20.dp)).padding(horizontal = 10.dp, vertical = 2.dp),
        color = stateColour(state), fontSize = 11.sp, fontWeight = FontWeight.Bold,
    )
}

@Composable
private fun Stat(label: String, value: String, colour: Color, modifier: Modifier) {
    Column(modifier.clip(RoundedCornerShape(12.dp)).background(colour).padding(12.dp)) {
        Text(label, color = Color.White.copy(alpha = 0.9f), fontSize = 11.sp, maxLines = 1)
        Text(value, color = Color.White, fontWeight = FontWeight.ExtraBold, fontSize = 17.sp, maxLines = 1)
    }
}

@Composable
fun InvoicesScreen(api: Api, session: Session) {
    var search by remember { mutableStateOf("") }
    var tab by remember { mutableStateOf("") }
    var open by remember { mutableStateOf<Int?>(null) }
    var creating by remember { mutableStateOf(false) }
    var refresh by remember { mutableStateOf(0) }
    var stats by remember { mutableStateOf<JSONObject?>(null) }

    if (creating) {
        NewInvoice(api, { creating = false }) { id -> creating = false; open = id; refresh++ }
        return
    }
    open?.let {
        InvoiceView(api, it) { open = null; refresh++ }
        return
    }

    Box(Modifier.fillMaxSize()) {
        Column {
            SearchBox("Search invoice # or customer", search) { search = it }
            Row(Modifier.horizontalScroll(rememberScrollState()).padding(horizontal = 12.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                listOf("" to "All", "pending" to "Unpaid", "overdue" to "Overdue", "paid" to "Paid").forEach { (key, label) ->
                    FilterChip(
                        selected = tab == key, onClick = { tab = key }, label = { Text(label) },
                        colors = FilterChipDefaults.filterChipColors(selectedContainerColor = Brand.red, selectedLabelColor = Color.White),
                    )
                }
            }
            PagedList(
                api, "/invoices", mapOf("q" to search, "tab" to tab), refresh,
                onPage = { stats = it.optJSONObject("stats") },
                header = {
                    stats?.let {
                        Column(Modifier.padding(horizontal = 12.dp, vertical = 6.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                Stat("Total invoices", it.text("count"), Color(0xFF1565C0), Modifier.weight(1f))
                                Stat("Unpaid / open", it.text("open"), Color(0xFFF57C00), Modifier.weight(1f))
                            }
                            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                Stat("Outstanding", it.text("outstanding"), Brand.red, Modifier.weight(1f))
                                Stat("Paid value", it.text("paid"), Brand.good, Modifier.weight(1f))
                            }
                        }
                    }
                },
            ) { invoice ->
                Panel(Modifier.padding(horizontal = 12.dp, vertical = 5.dp), onClick = { open = invoice.getInt("id") }) {
                    Column(Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(3.dp)) {
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            Text(invoice.text("customer"), Modifier.weight(1f), fontWeight = FontWeight.Bold, color = Brand.ink)
                            Text(invoice.text("total"), fontWeight = FontWeight.ExtraBold, color = Brand.ink)
                        }
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            Text("${invoice.text("number")} · due ${invoice.text("due")}", Modifier.weight(1f), fontSize = 12.sp, color = Brand.muted)
                            Badge(invoice.text("state"))
                        }
                    }
                }
            }
        }
        if (session.can("invoices.create")) {
            FloatingActionButton(onClick = { creating = true }, Modifier.align(Alignment.BottomEnd).padding(16.dp), containerColor = Brand.red, contentColor = Color.White) {
                Icon(Icons.Filled.Add, contentDescription = "New invoice")
            }
        }
    }
}

@Composable
private fun InvoiceView(api: Api, id: Int, close: () -> Unit) {
    var data by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var attempt by remember { mutableStateOf(0) }
    var part by remember { mutableStateOf(false) }
    var method by remember { mutableStateOf("") }
    var amount by remember { mutableStateOf("") }
    var confirming by remember { mutableStateOf(false) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current

    BackHandler(onBack = close)
    LaunchedEffect(id, attempt) {
        try {
            data = api.getObject("/invoices/$id")
        } catch (e: ApiError) {
            error = e.message
        }
    }
    val invoice = data
    if (invoice == null) {
        Column {
            OutlinedButton(onClick = close, modifier = Modifier.padding(12.dp)) { Text("Back") }
            Waiting(error) { attempt++ }
        }
        return
    }
    val total = invoice.optLong("total_kobo")

    Column(Modifier.fillMaxSize().imePadding().verticalScroll(rememberScrollState()).padding(12.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            OutlinedButton(onClick = close) { Text("Back") }
            Spacer(Modifier.width(10.dp))
            Text(invoice.text("number"), Modifier.weight(1f), fontWeight = FontWeight.Bold, fontSize = 15.sp)
            Badge(invoice.text("state"))
        }
        Panel {
            Column(Modifier.padding(14.dp)) {
                Text(invoice.text("customer"), fontWeight = FontWeight.Bold, fontSize = 18.sp)
                if (invoice.text("phone").isNotBlank()) Text(invoice.text("phone"), color = Brand.muted)
                Figure("Invoice date", invoice.text("date"))
                Figure("Due", invoice.text("due"))
                Figure("Order channel", invoice.text("channel"))
                Figure("Created by", invoice.text("created_by"))
                Figure("Deliver to", invoice.text("deliver_to").ifBlank { "Collected at the warehouse" })
                if (invoice.text("delivery_note").isNotBlank()) Figure("Delivery note", invoice.text("delivery_note"))
                if (invoice.text("sale").isNotBlank()) Figure("Sale", invoice.text("sale"))
                if (invoice.text("notes").isNotBlank()) Text(invoice.text("notes"), color = Brand.muted)
            }
        }
        Panel {
            Column(Modifier.padding(14.dp)) {
                invoice.list("lines").forEach {
                    Row(Modifier.padding(vertical = 4.dp)) {
                        Column(Modifier.weight(1f)) {
                            Text(it.text("name"), fontWeight = FontWeight.SemiBold)
                            Text("${it.text("quantity")} × ${it.text("price")}", fontSize = 12.sp, color = Brand.muted)
                        }
                        Text(it.text("amount"), fontWeight = FontWeight.Bold)
                    }
                }
                HorizontalDivider(Modifier.padding(vertical = 6.dp))
                invoice.list("sums").forEach { Figure(it.text("label"), it.text("value"), it.text("label") == "Total") }
            }
        }
        val accounts = invoice.optJSONArray("accounts")?.strings().orEmpty()
        if (accounts.isNotEmpty()) {
            Panel { Column(Modifier.padding(14.dp)) { Text("Pay into", fontWeight = FontWeight.Bold); accounts.forEach { Text(it) } } }
        }
        if (invoice.text("problem").isNotBlank()) ErrorText("This invoice cannot be marked as paid: ${invoice.text("problem")}")
        ErrorText(error)
        OutlinedButton(modifier = Modifier.fillMaxWidth(), onClick = {
            error = null
            scope.launch {
                try {
                    sharePdf(context, "Invoice ${invoice.text("number")}", api.download("/invoices/$id/pdf"))
                } catch (e: ApiError) {
                    error = e.message
                } catch (e: Exception) {
                    error = "This phone could not share the PDF."
                }
            }
        }) { Text("Share PDF on WhatsApp") }

        if (invoice.optBoolean("can_pay")) {
            val methods = invoice.optJSONArray("methods")?.strings().orEmpty()
            Panel {
                Column(Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text("Receive payment & complete sale", fontWeight = FontWeight.Bold)
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        FilterChip(selected = !part, onClick = { part = false; amount = "" }, label = { Text("Full payment") })
                        FilterChip(selected = part, onClick = { part = true; amount = "" }, label = { Text("Part payment") })
                    }
                    Choice("Paid by", methods, method.ifBlank { "Choose" }) { method = methods[it] }
                    Field(if (part) "Amount received (₦)" else "Amount received (₦), blank = ${naira(total)}", amount, { amount = it }, number = true)
                    Button(
                        enabled = !busy, modifier = Modifier.fillMaxWidth().height(48.dp), shape = RoundedCornerShape(10.dp),
                        onClick = { if (method.isBlank()) error = "Choose how the customer paid." else confirming = true },
                    ) { Text("Mark as Paid", fontWeight = FontWeight.Bold) }
                }
            }
        }
    }

    if (confirming) {
        FormDialog("Record this payment?", "Yes, record it", { confirming = false }, busy, onConfirm = {
            busy = true
            error = null
            scope.launch {
                try {
                    api.post("/invoices/$id/paid", JSONObject().put("method", method).put("type", if (part) "part" else "full").put("amount", amount.trim()))
                    amount = ""
                    attempt++
                } catch (e: ApiError) {
                    error = e.message
                }
                confirming = false
                busy = false
            }
        }) { Text("${invoice.text("number")}: the drinks will leave stock.") }
    }
}

/** A long list to choose from, narrowed by typing. */
@Composable
private fun SearchChoice(title: String, options: List<String>, close: () -> Unit, pick: (Int) -> Unit) {
    var search by remember { mutableStateOf("") }
    FormDialog(title, "Close", close, onConfirm = close) {
        Field("Search", search, { search = it })
        options.withIndex().filter { it.value.contains(search.trim(), ignoreCase = true) }.take(60).forEach { (index, option) ->
            Text(option, Modifier.fillMaxWidth().clickable { pick(index) }.padding(vertical = 12.dp))
            HorizontalDivider()
        }
    }
}

@Composable
private fun NewInvoice(api: Api, close: () -> Unit, saved: (Int) -> Unit) {
    var options by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var attempt by remember { mutableStateOf(0) }
    var customer by remember { mutableStateOf<JSONObject?>(null) }
    var oneTime by remember { mutableStateOf(false) }
    var name by remember { mutableStateOf("") }
    var phone by remember { mutableStateOf("") }
    var channel by remember { mutableStateOf("Phone") }
    var due by remember { mutableStateOf("") }
    var address by remember { mutableStateOf("") }
    var notes by remember { mutableStateOf("") }
    var lines by remember { mutableStateOf<List<Pair<JSONObject, String>>>(emptyList()) }
    var pickingCustomer by remember { mutableStateOf(false) }
    var pickingItem by remember { mutableStateOf(false) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    BackHandler(onBack = close)
    LaunchedEffect(attempt) {
        try {
            options = api.getObject("/invoices/options").also { due = it.text("today") }
        } catch (e: ApiError) {
            error = e.message
        }
    }
    val loaded = options
    if (loaded == null) {
        Column {
            OutlinedButton(onClick = close, modifier = Modifier.padding(12.dp)) { Text("Back") }
            Waiting(error) { attempt++ }
        }
        return
    }
    val customers = loaded.list("customers")
    val items = loaded.list("items")
    val channels = loaded.optJSONArray("channels")?.strings().orEmpty()

    Column(Modifier.fillMaxSize().imePadding().verticalScroll(rememberScrollState()).padding(12.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            OutlinedButton(onClick = close) { Text("Back") }
            Spacer(Modifier.width(10.dp))
            Text("New invoice", fontWeight = FontWeight.Bold, fontSize = 18.sp)
        }
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            FilterChip(selected = !oneTime, onClick = { oneTime = false }, label = { Text("Saved customer") })
            FilterChip(selected = oneTime, onClick = { oneTime = true }, label = { Text("One-time customer") })
        }
        if (oneTime) {
            Field("Name", name, { name = it })
            Field("Phone", phone, { phone = it })
        } else {
            OutlinedButton(onClick = { pickingCustomer = true }, modifier = Modifier.fillMaxWidth()) { Text(customer?.text("name") ?: "Choose the customer") }
        }
        lines.forEachIndexed { index, (item, quantity) ->
            Panel {
                Row(Modifier.padding(10.dp), verticalAlignment = Alignment.CenterVertically) {
                    Column(Modifier.weight(1f)) {
                        Text(item.text("label"), fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                        Text(item.text("price"), fontSize = 12.sp, color = Brand.muted)
                    }
                    Field("Qty", quantity, { typed -> lines = lines.mapIndexed { i, line -> if (i == index) line.first to typed else line } }, Modifier.width(90.dp), number = true)
                    IconButton(onClick = { lines = lines.filterIndexed { i, _ -> i != index } }) { Icon(Icons.Filled.Close, contentDescription = "Remove") }
                }
            }
        }
        OutlinedButton(onClick = { pickingItem = true }, modifier = Modifier.fillMaxWidth()) { Text("Add item") }
        Choice("Order channel", channels, channel) { channel = channels[it] }
        DateButton("Due date", due) { due = it }
        Field("Deliver to (blank = collected)", address, { address = it })
        Field("Notes (optional)", notes, { notes = it })
        ErrorText(error)
        Button(
            enabled = !busy, modifier = Modifier.fillMaxWidth().height(48.dp), shape = RoundedCornerShape(10.dp),
            onClick = {
                busy = true
                error = null
                scope.launch {
                    try {
                        val wanted = JSONArray()
                        lines.forEach { (item, quantity) -> wanted.put(JSONObject().put("what", item.text("what")).put("qty", quantity)) }
                        val body = JSONObject()
                            .put("token", loaded.text("token"))
                            .put("customer_id", if (oneTime) "new" else customer?.getInt("id")?.toString() ?: "")
                            .put("buyer_name", name).put("buyer_phone", phone)
                            .put("order_channel", channel).put("due_date", due)
                            .put("delivery_address", address).put("notes", notes)
                            .put("items", wanted)
                        saved(api.post("/invoices", body).getInt("id"))
                    } catch (e: ApiError) {
                        error = e.message
                    }
                    busy = false
                }
            },
        ) { Text("Create invoice", fontWeight = FontWeight.Bold) }
        Text("Nothing leaves stock until the invoice is marked as paid.", fontSize = 12.sp, color = Brand.muted)
    }

    if (pickingCustomer) {
        SearchChoice("Customer", customers.map { it.text("name") }, { pickingCustomer = false }) { customer = customers[it]; pickingCustomer = false }
    }
    if (pickingItem) {
        SearchChoice("Add item", items.map { "${it.text("label")} · ${it.text("price")}" }, { pickingItem = false }) {
            lines = lines + (items[it] to "1")
            pickingItem = false
        }
    }
}
