package com.technofortress.valence

import android.Manifest
import android.os.Build
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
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

@Composable
fun LoginScreen(api: Api, done: (JSONObject) -> Unit) {
    var identifier by remember { mutableStateOf("") }
    var password by remember { mutableStateOf("") }
    var code by remember { mutableStateOf("") }
    var challenge by remember { mutableStateOf<String?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    fun submit() {
        busy = true
        error = null
        scope.launch {
            try {
                val body = JSONObject().put("device", "${Build.MANUFACTURER} ${Build.MODEL}")
                val answer = challenge?.let { api.post("/login/code", body.put("challenge", it).put("code", code.trim())) }
                    ?: api.post("/login", body.put("identifier", identifier.trim()).put("password", password))
                if (answer.optBoolean("needs_code")) {
                    challenge = answer.getString("challenge")
                } else {
                    api.token = answer.getString("token")
                    done(answer)
                }
            } catch (e: ApiError) {
                error = e.message
            }
            busy = false
        }
    }

    Column(
        Modifier.fillMaxSize().imePadding().verticalScroll(rememberScrollState()).padding(24.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Center,
    ) {
        Column(Modifier.widthIn(max = 400.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            Text("Valence", style = MaterialTheme.typography.headlineLarge, fontWeight = FontWeight.Bold, color = MaterialTheme.colorScheme.primary)
            if (challenge == null) {
                Text("Sign in with the same details as the website.")
                Field("Email or username", identifier, { identifier = it })
                Field("Password", password, { password = it }, secret = true)
            } else {
                Text("A 6-digit code has been emailed to you.")
                Field("Code", code, { code = it }, number = true)
            }
            ErrorText(error)
            Button(onClick = ::submit, enabled = !busy, modifier = Modifier.fillMaxWidth()) { Text(if (busy) "Please wait…" else "Sign in") }
            if (challenge != null) TextButton(onClick = { challenge = null; code = "" }) { Text("Start again") }
        }
    }
}

@Composable
fun DashboardScreen(api: Api) {
    var data by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var attempt by remember { mutableStateOf(0) }

    LaunchedEffect(attempt) {
        error = null
        try {
            data = api.getObject("/dashboard")
        } catch (e: ApiError) {
            error = e.message
        }
    }

    val loaded = data ?: return Waiting(error) { attempt++ }

    // One column on a phone, more on a tablet.
    LazyVerticalGrid(
        columns = GridCells.Adaptive(300.dp),
        modifier = Modifier.fillMaxSize().padding(horizontal = 12.dp),
        horizontalArrangement = Arrangement.spacedBy(12.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        item(span = { GridItemSpan(maxLineSpan) }) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(loaded.text("date") + if (loaded.optBoolean("own_only")) " · your own sales only" else "", Modifier.weight(1f))
                TextButton(onClick = { attempt++ }) { Text("Refresh") }
            }
            ErrorText(error)
        }
        for (section in loaded.list("sections")) {
            item(span = { GridItemSpan(maxLineSpan) }) { Text(section.text("title"), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold) }
            items(section.list("cards")) { card ->
                Card(Modifier.fillMaxWidth()) {
                    Column(Modifier.padding(14.dp)) {
                        Text(card.text("title"), style = MaterialTheme.typography.labelLarge)
                        Text(card.text("value"), style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Bold)
                        Text(card.text("note"), style = MaterialTheme.typography.bodySmall)
                        val rows = card.list("rows")
                        if (rows.isNotEmpty()) HorizontalDivider(Modifier.padding(vertical = 6.dp))
                        rows.take(5).forEach { Figure(it.text("name"), it.text("value")) }
                        if (rows.size > 5) Text("and ${rows.size - 5} more", style = MaterialTheme.typography.bodySmall)
                    }
                }
            }
        }
    }
}

@Composable
fun ProductsScreen(api: Api, session: Session) {
    var search by remember { mutableStateOf("") }
    var lowOnly by remember { mutableStateOf(false) }
    var adding by remember { mutableStateOf(false) }
    var refresh by remember { mutableStateOf(0) }
    var options by remember { mutableStateOf(JSONObject()) }

    Column {
        Field("Search by name, SKU or barcode", search, { search = it }, Modifier.fillMaxWidth().padding(horizontal = 12.dp))
        Row(Modifier.padding(horizontal = 12.dp), verticalAlignment = Alignment.CenterVertically) {
            FilterChip(selected = lowOnly, onClick = { lowOnly = !lowOnly }, label = { Text("Low stock") })
            Column(Modifier.weight(1f), horizontalAlignment = Alignment.End) {
                if (session.can("products.create")) Button(onClick = { adding = true }) { Text("Add product") }
            }
        }
        PagedList(api, "/products", mapOf("q" to search, "status" to if (lowOnly) "low" else ""), refresh, onPage = { options = it }) {
            ListRow(
                title = it.text("name"),
                detail = listOf(it.text("sku"), it.text("category"), "Cost ${it.text("cost")}").filter(String::isNotBlank).joinToString(" · "),
                figure = it.text("price"),
                note = "Stock ${it.text("stock")}",
            )
        }
    }
    if (adding) AddProduct(api, options, { adding = false }) { adding = false; refresh++ }
}

@Composable
private fun AddProduct(api: Api, options: JSONObject, close: () -> Unit, saved: () -> Unit) {
    val categories = options.list("categories")
    val units = options.optJSONArray("units")?.strings().orEmpty().ifEmpty { listOf("Piece") }
    val bulkUnits = options.optJSONArray("bulk_units")?.strings().orEmpty()
    var name by remember { mutableStateOf("") }
    var barcode by remember { mutableStateOf("") }
    var category by remember { mutableStateOf<JSONObject?>(null) }
    var unit by remember { mutableStateOf(units.first()) }
    var cost by remember { mutableStateOf("") }
    var price by remember { mutableStateOf("") }
    var stock by remember { mutableStateOf("") }
    var minimum by remember { mutableStateOf("") }
    var expiry by remember { mutableStateOf("") }
    var bulkUnit by remember { mutableStateOf("") }
    var per by remember { mutableStateOf("") }
    var bulkPrice by remember { mutableStateOf("") }
    var scanning by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    FormDialog("Add product", "Save", close, busy, onConfirm = {
        busy = true
        error = null
        scope.launch {
            try {
                val body = JSONObject()
                    .put("name", name).put("barcode", barcode).put("unit", unit)
                    .put("cost", cost).put("selling_price", price).put("stock", stock)
                    .put("min_stock_level", minimum).put("status", "active")
                category?.let { body.put("category_id", it.getInt("id")) }
                if (expiry.isNotBlank()) body.put("expiry_date", expiry)
                if (bulkUnit.isNotBlank()) {
                    body.put("allow_bulk_sale", true)
                        .put("bulk_unit", JSONArray().put(bulkUnit))
                        .put("units_per_bulk", JSONArray().put(per))
                        .put("bulk_price", JSONArray().put(bulkPrice))
                }
                api.post("/products", body)
                saved()
            } catch (e: ApiError) {
                error = e.message
            }
            busy = false
        }
    }) {
        ErrorText(error)
        Field("Name", name, { name = it })
        Row(verticalAlignment = Alignment.CenterVertically) {
            Field("Barcode", barcode, { barcode = it }, Modifier.weight(1f))
            TextButton(onClick = { scanning = !scanning }) { Text(if (scanning) "Stop" else "Scan") }
        }
        if (scanning) Scanner { barcode = it; scanning = false }
        if (categories.isNotEmpty()) {
            Choice("Category", categories.map { it.text("name") }, category?.text("name") ?: "None") { category = categories[it] }
        }
        Choice("Unit", units, unit) { unit = units[it] }
        Field("Cost (₦)", cost, { cost = it }, number = true)
        Field("Selling price (₦)", price, { price = it }, number = true)
        Field("Quantity in stock", stock, { stock = it }, number = true)
        Field("Low stock level", minimum, { minimum = it }, number = true)
        DateButton("Expiry date", expiry) { expiry = it }
        if (bulkUnits.isNotEmpty()) {
            Choice("Also sold by", listOf("Not in bulk") + bulkUnits, bulkUnit.ifBlank { "Not in bulk" }) {
                bulkUnit = if (it == 0) "" else bulkUnits[it - 1]
            }
        }
        if (bulkUnit.isNotBlank()) {
            Field("Units in one $bulkUnit", per, { per = it }, number = true)
            Field("Price of one $bulkUnit (₦)", bulkPrice, { bulkPrice = it }, number = true)
        }
    }
}

@Composable
fun SalesScreen(api: Api, printer: Printer) {
    var search by remember { mutableStateOf("") }
    var refunded by remember { mutableStateOf(false) }
    var from by remember { mutableStateOf("") }
    var to by remember { mutableStateOf("") }
    var stats by remember { mutableStateOf<JSONObject?>(null) }
    var open by remember { mutableStateOf<Int?>(null) }
    var refresh by remember { mutableStateOf(0) }

    val sale = open
    if (sale != null) {
        SlipScreen(api, printer, "/sales/$sale/receipt", saleId = sale) { open = null; refresh++ }
        return
    }

    Column {
        Field("Search number, salesman or staff", search, { search = it }, Modifier.fillMaxWidth().padding(horizontal = 12.dp))
        Row(Modifier.padding(horizontal = 12.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            FilterChip(selected = !refunded, onClick = { refunded = false }, label = { Text("Overview") })
            FilterChip(selected = refunded, onClick = { refunded = true }, label = { Text("Refunded") })
            if (from.isNotBlank() || to.isNotBlank()) TextButton(onClick = { from = ""; to = "" }) { Text("Clear dates") }
        }
        Row(Modifier.padding(horizontal = 12.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            Column(Modifier.weight(1f)) { DateButton("From", from) { from = it } }
            Column(Modifier.weight(1f)) { DateButton("To", to) { to = it } }
        }
        PagedList(
            api, "/sales", mapOf("q" to search, "tab" to if (refunded) "refunded" else "", "from" to from, "to" to to), refresh,
            onPage = { stats = it.optJSONObject("stats") },
            header = {
                stats?.let { Column(Modifier.padding(16.dp)) { Figure("Total sales", it.text("total"), true); Figure("Transactions", it.text("count")); Figure("Items sold", it.text("items")) } }
            },
        ) {
            ListRow(
                title = it.text("number") + " · " + it.text("customer"),
                detail = it.text("date") + " · " + it.text("staff"),
                figure = it.text("total"),
                note = listOf(it.text("methods"), it.text("status")).filter(String::isNotBlank).joinToString(" · "),
            ) { open = it.getInt("id") }
        }
    }
}

@Composable
fun CustomersScreen(api: Api, session: Session) {
    var search by remember { mutableStateOf("") }
    var open by remember { mutableStateOf<Int?>(null) }
    var adding by remember { mutableStateOf(false) }
    var refresh by remember { mutableStateOf(0) }

    Column {
        Field("Search by name, phone or ID", search, { search = it }, Modifier.fillMaxWidth().padding(horizontal = 12.dp))
        if (session.can("customers.create")) {
            Button(onClick = { adding = true }, modifier = Modifier.padding(horizontal = 12.dp)) { Text("Add salesman") }
        }
        PagedList(api, "/customers", mapOf("q" to search), refresh) {
            ListRow(
                title = it.text("name"),
                detail = listOf(it.text("code"), it.text("phone")).filter(String::isNotBlank).joinToString(" · "),
                figure = it.text("owes").let { owes -> if (owes.isBlank()) "" else "Owes $owes" },
                note = if (it.text("status") == "blocked") "Blocked" else "",
            ) { open = it.getInt("id") }
        }
    }
    open?.let { CustomerDetail(api, it) { open = null } }
    if (adding) AddCustomer(api, { adding = false }) { adding = false; refresh++ }
}

@Composable
private fun CustomerDetail(api: Api, id: Int, close: () -> Unit) {
    var data by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(id) {
        try {
            data = api.getObject("/customers/$id")
        } catch (e: ApiError) {
            error = e.message
        }
    }
    val customer = data?.optJSONObject("data")

    FormDialog(customer?.text("name") ?: "Salesman", "Close", close, onConfirm = close) {
        ErrorText(error)
        customer?.let {
            Figure("ID", it.text("code"))
            if (it.text("phone").isNotBlank()) Figure("Phone", it.text("phone"))
            if (it.text("email").isNotBlank()) Figure("Email", it.text("email"))
            if (it.text("address").isNotBlank()) Figure("Address", it.text("address"))
            Figure("Status", it.text("status"))
            if (it.text("owes").isNotBlank()) Figure("Owes", it.text("owes"), true)
        }
        data?.list("debts")?.forEach { Figure(it.text("label") + it.text("due").let { due -> if (due.isBlank()) "" else " · due $due" }, it.text("amount")) }
        data?.list("crates")?.forEach { Figure("Empty ${it.text("type")} to return", it.text("balance")) }
    }
}

@Composable
private fun AddCustomer(api: Api, close: () -> Unit, saved: () -> Unit) {
    var name by remember { mutableStateOf("") }
    var phone by remember { mutableStateOf("") }
    var email by remember { mutableStateOf("") }
    var address by remember { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    FormDialog("Add salesman", "Save", close, busy, onConfirm = {
        busy = true
        scope.launch {
            try {
                api.post("/customers", JSONObject().put("name", name).put("phone", phone).put("email", email).put("address", address))
                saved()
            } catch (e: ApiError) {
                error = e.message
            }
            busy = false
        }
    }) {
        ErrorText(error)
        Field("Name", name, { name = it })
        Field("Phone", phone, { phone = it })
        Field("Email", email, { email = it })
        Field("Address", address, { address = it })
    }
}

@Composable
fun PrinterScreen(printer: Printer) {
    var kind by remember { mutableStateOf(printer.kind) }
    var address by remember { mutableStateOf(printer.address) }
    var paired by remember { mutableStateOf<List<kotlin.Pair<String, String>>>(emptyList()) }
    var message by remember { mutableStateOf<String?>(null) }
    val scope = rememberCoroutineScope()

    fun loadPaired() {
        paired = runCatching { printer.paired() }.getOrDefault(emptyList())
        message = if (paired.isEmpty()) "No paired printers. Pair it in the phone's Bluetooth settings first." else null
    }
    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        if (granted) loadPaired() else message = "Bluetooth permission was refused."
    }
    fun askPaired() {
        if (Build.VERSION.SDK_INT >= 31) permission.launch(Manifest.permission.BLUETOOTH_CONNECT) else loadPaired()
    }
    fun choose(newKind: String) {
        if (newKind != kind) {
            kind = newKind
            address = ""
            printer.kind = newKind
            printer.address = ""
        }
        if (newKind == "bluetooth") askPaired()
    }

    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            FilterChip(selected = kind == "network", onClick = { choose("network") }, label = { Text("Network (Wi-Fi)") })
            FilterChip(selected = kind == "bluetooth", onClick = { choose("bluetooth") }, label = { Text("Bluetooth") })
        }
        if (kind == "network") {
            Field("Printer IP address, e.g. 192.168.1.50", address, { address = it; printer.address = it })
        } else {
            OutlinedButton(onClick = ::askPaired) { Text("Show paired printers") }
            paired.forEach { (name, mac) ->
                ListRow(name, mac, figure = if (mac == address) "✓" else "") { address = mac; printer.address = mac }
            }
        }
        Button(onClick = {
            scope.launch {
                message = try {
                    val rows = JSONArray()
                        .put(JSONObject().put("kind", "title").put("left", "Valence"))
                        .put(JSONObject().put("kind", "center").put("left", "Printer test"))
                        .put(JSONObject().put("kind", "pair").put("left", "Naira sign").put("right", "₦1,234.50"))
                    printer.print(drawSlip(JSONObject().put("paper", 80).put("rows", rows)))
                    "Test sent to the printer."
                } catch (e: ApiError) {
                    e.message
                }
            }
        }) { Text("Print a test") }
        message?.let { Text(it) }
    }
}
