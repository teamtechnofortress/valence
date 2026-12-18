package com.technofortress.valence

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items as gridItems
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.height
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.unit.sp
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.QrCodeScanner
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material.icons.filled.Search
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.ui.graphics.Color
import androidx.compose.material3.Button
import androidx.compose.material3.Checkbox
import androidx.compose.material3.FilledTonalIconButton
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.filled.Remove
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Tab
import androidx.compose.material3.TabRow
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
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/** The sale being built. Kept while the user looks at other screens. */
class TillState {
    var data by mutableStateOf<JSONObject?>(null)
    var items by mutableStateOf<List<Item>>(emptyList())
    var customers by mutableStateOf<List<JSONObject>>(emptyList())
    var cart by mutableStateOf<List<Line>>(emptyList())
    var customer by mutableStateOf<JSONObject?>(null)
    var discountType by mutableStateOf("percent")
    var discount by mutableStateOf("")
    var note by mutableStateOf("")
    var storeCredit by mutableStateOf(false)
    var savedId by mutableStateOf<Int?>(null)

    /** Sent with the sale: the same cart sent twice (a lost connection) is still one sale. */
    var token by mutableStateOf(UUID.randomUUID().toString())

    suspend fun load(api: Api) {
        val till = api.getObject("/till")
        items = parseItems(till.optJSONArray("products")) + parseItems(till.optJSONArray("services"))
        customers = till.list("customers")
        data = till
    }

    fun clear() {
        cart = emptyList()
        customer = null
        discount = ""
        discountType = "percent"
        note = ""
        storeCredit = false
        savedId = null
        token = UUID.randomUUID().toString()
    }

    /** What the server needs to price or keep this cart. */
    fun body(): JSONObject = JSONObject()
        .put("items", cart.toJson())
        .put("customer_id", customer?.getInt("id") ?: JSONObject.NULL)
        .put("discount_type", discountType)
        .put("discount_value", discount)
        .put("saved_id", savedId ?: JSONObject.NULL)

    /** Puts a saved sale back on screen. False when something in it can no longer be sold. */
    fun open(saved: JSONObject): Boolean {
        val stored = saved.getJSONObject("cart")
        val lines = stored.list("items").map { wanted ->
            val item = items.firstOrNull { it.type == wanted.text("type") && it.id == wanted.getInt("id") } ?: return false
            val variant = item.variants.firstOrNull { it.id == wanted.optInt("variant_id") }
            val tier = item.tiers.firstOrNull { it.id == wanted.optInt("bulk_id") }
            if ((item.variants.isNotEmpty() && variant == null) || (wanted.optInt("bulk_id") != 0 && tier == null)) return false
            Line(item, variant, tier, wanted.text("qty"), wanted.text("price"))
        }
        clear()
        cart = lines
        savedId = saved.getInt("id")
        customer = saved.optJSONObject("customer")
        customer?.let { chosen -> if (customers.none { it.getInt("id") == chosen.getInt("id") }) customers = customers + chosen }
        discountType = stored.text("discount_type").ifBlank { "percent" }
        discount = stored.text("discount_value")
        note = stored.text("note")
        return true
    }
}

@Composable
fun SellScreen(api: Api, printer: Printer, session: Session, till: TillState) {
    var error by remember { mutableStateOf<String?>(null) }
    var attempt by remember { mutableStateOf(0) }
    // The receipt or docket to show, with a line to go with it.
    var slip by remember { mutableStateOf<kotlin.Pair<String, String>?>(null) }
    var cartTab by remember { mutableStateOf(false) }

    LaunchedEffect(attempt) {
        error = null
        try {
            till.load(api)
        } catch (e: ApiError) {
            error = e.message
        }
    }

    val data = till.data ?: return Waiting(error) { attempt++ }

    slip?.let { (path, message) ->
        SlipScreen(api, printer, path, message) { slip = null }
        return
    }

    BoxWithConstraints(Modifier.fillMaxSize()) {
        if (maxWidth >= 700.dp) {
            Row {
                ProductPicker(till, data, error, Modifier.weight(1.2f).fillMaxHeight()) { attempt++ }
                CartPane(api, session, till, data, Modifier.weight(1f).fillMaxHeight()) { path, message -> slip = path to message; attempt++ }
            }
        } else {
            Column {
                TabRow(selectedTabIndex = if (cartTab) 1 else 0) {
                    Tab(selected = !cartTab, onClick = { cartTab = false }, text = { Text("Products") })
                    Tab(selected = cartTab, onClick = { cartTab = true }, text = { Text("Cart (${till.cart.size})") })
                }
                if (cartTab) {
                    CartPane(api, session, till, data, Modifier.fillMaxSize()) { path, message -> slip = path to message; cartTab = false; attempt++ }
                } else {
                    ProductPicker(till, data, error, Modifier.fillMaxSize()) { attempt++ }
                }
            }
        }
    }
}

@Composable
private fun ProductPicker(till: TillState, data: JSONObject, error: String?, modifier: Modifier, reload: () -> Unit) {
    var search by remember { mutableStateOf("") }
    var scanning by remember { mutableStateOf(false) }
    var status by remember { mutableStateOf("") }
    var choosing by remember { mutableStateOf<kotlin.Pair<Item, Variant?>?>(null) }
    val locked = data.optBoolean("locked")
    val anyStock = data.optBoolean("negativeStock")

    fun soldOut(item: Item) = item.type == "product" && !anyStock && item.stock <= 0

    fun add(item: Item, variant: Variant?) {
        till.cart = till.cart.plus(item, variant, null, 1.0)
        status = "Added ${item.name} · ${till.cart.size} in cart"
    }

    fun code(text: String) {
        val hits = findByCode(till.items, text)
        when {
            hits.isEmpty() -> status = "Not found: $text"
            hits.size > 1 -> { search = text; status = "Several match. Pick one." }
            soldOut(hits[0].first) -> status = "${hits[0].first.name} is out of stock"
            hits[0].first.variants.isNotEmpty() && hits[0].second == null -> choosing = hits[0]
            else -> { add(hits[0].first, hits[0].second); search = "" }
        }
    }

    if (locked) {
        Column(modifier) { Note("Open a saved sale from the Cart to take payment.") }
        return
    }

    Column(modifier) {
        Row(Modifier.padding(horizontal = 12.dp, vertical = 8.dp), verticalAlignment = Alignment.CenterVertically) {
            OutlinedTextField(
                value = search,
                onValueChange = { search = it },
                placeholder = { Text("Search or scan barcode") },
                leadingIcon = { Icon(Icons.Filled.Search, contentDescription = null) },
                shape = RoundedCornerShape(10.dp),
                colors = OutlinedTextFieldDefaults.colors(focusedContainerColor = Color.White, unfocusedContainerColor = Color.White, focusedBorderColor = Brand.red),
                singleLine = true,
                modifier = Modifier.weight(1f),
                // A plug-in or Bluetooth scanner types the code and presses Enter.
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Done),
                keyboardActions = KeyboardActions(onDone = { code(search) }),
            )
            IconButton(onClick = { scanning = !scanning }) {
                Icon(if (scanning) Icons.Filled.Close else Icons.Filled.QrCodeScanner, contentDescription = "Scan with camera")
            }
            IconButton(onClick = reload) { Icon(Icons.Filled.Refresh, contentDescription = "Reload products") }
        }
        if (scanning) Scanner(::code)
        if (status.isNotBlank()) Text(status, Modifier.padding(horizontal = 16.dp, vertical = 4.dp), fontWeight = FontWeight.SemiBold)
        ErrorText(error)
        val found = remember(till.items, search) { till.items.filter { it.matches(search) } }
        LazyVerticalGrid(
            columns = GridCells.Adaptive(150.dp),
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(12.dp),
            horizontalArrangement = Arrangement.spacedBy(10.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp),
        ) {
            gridItems(found, key = { "${it.type}-${it.id}" }) { item ->
                val out = soldOut(item)
                Panel(Modifier.alpha(if (out) 0.5f else 1f), onClick = {
                    when {
                        out -> status = "${item.name} is out of stock"
                        else -> choosing = item to null
                    }
                }) {
                    Column(Modifier.padding(10.dp), verticalArrangement = Arrangement.spacedBy(3.dp)) {
                        ProductPicture(item.image, Modifier.fillMaxWidth().height(84.dp))
                        Text(item.name, fontWeight = FontWeight.SemiBold, color = Brand.ink, maxLines = 2, fontSize = 14.sp, minLines = 2)
                        Text(naira(item.price), color = Brand.red, fontWeight = FontWeight.Bold)
                        Text(
                            if (item.type == "service") "Service" else if (out) "Out of stock" else "Stock ${plain(item.stock)} ${item.unit}",
                            fontSize = 12.sp, color = if (out) Brand.bad else Brand.muted, maxLines = 1,
                        )
                    }
                }
            }
        }
    }

    choosing?.let { (item, scanned) ->
        var variant by remember(item) { mutableStateOf(scanned ?: item.variants.firstOrNull()) }
        var tier by remember(item) { mutableStateOf<Tier?>(null) }
        var quantity by remember(item) { mutableStateOf("1") }
        FormDialog(item.name, "Add to cart", { choosing = null }, onConfirm = {
            val number = quantity.toDoubleOrNull() ?: 0.0
            if (number > 0) {
                till.cart = till.cart.plus(item, variant, tier, number)
                status = "Added ${item.name} · ${till.cart.size} in cart"
                search = ""
                choosing = null
            }
        }) {
            if (item.variants.isNotEmpty()) {
                Choice("Colour / size", item.variants.map { "${it.label} (stock ${plain(it.stock)})" }, variant?.label ?: "") { variant = item.variants[it] }
            }
            if (item.tiers.isNotEmpty()) {
                val names = listOf("Single ${item.unit}") + item.tiers.map { "${it.unit} of ${it.per} · ${naira(it.price)}" }
                Choice("Sell as", names, tier?.let { "${it.unit} of ${it.per}" } ?: names.first()) { tier = if (it == 0) null else item.tiers[it - 1] }
            }
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                FilledTonalIconButton(onClick = { quantity = plain(maxOf(1.0, (quantity.toDoubleOrNull() ?: 1.0) - 1)) }) {
                    Icon(Icons.Filled.Remove, contentDescription = "One less")
                }
                Box(Modifier.weight(1f)) { Field("Quantity", quantity, { quantity = it }, number = true) }
                FilledTonalIconButton(onClick = { quantity = plain((quantity.toDoubleOrNull() ?: 0.0) + 1) }) {
                    Icon(Icons.Filled.Add, contentDescription = "One more")
                }
            }
            Figure("Price", naira(tier?.price ?: variant?.price ?: item.price), true)
            if (item.type == "product") Figure("In stock", "${plain(variant?.stock ?: item.stock)} ${item.unit}", false)
        }
    }
}

@Composable
private fun CartPane(api: Api, session: Session, till: TillState, data: JSONObject, modifier: Modifier, show: (String, String) -> Unit) {
    var quote by remember { mutableStateOf<JSONObject?>(null) }
    var quoted by remember { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var message by remember { mutableStateOf("") }
    var editing by remember { mutableStateOf<Line?>(null) }
    var picking by remember { mutableStateOf(false) }
    var savedOpen by remember { mutableStateOf(false) }
    var paying by remember { mutableStateOf(false) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val locked = data.optBoolean("locked")

    val wanted = if (till.cart.isEmpty()) "" else till.body().put("use_store_credit", till.storeCredit).toString()
    // Every change is priced by the server, so tax, discount limits and price rights match the website.
    LaunchedEffect(wanted) {
        if (wanted.isEmpty()) {
            quote = null
            error = null
            return@LaunchedEffect
        }
        delay(250)
        try {
            quote = api.post("/till/quote", JSONObject(wanted))
            quoted = wanted
            error = null
        } catch (e: ApiError) {
            quote = null
            error = e.message
        }
    }
    val ready = quote != null && quoted == wanted

    // As on the website: every new sale names its salesman.
    fun withSalesman(action: () -> Unit) {
        if (till.customer == null) {
            message = "Choose a salesman first."
            picking = true
        } else {
            message = ""
            action()
        }
    }

    fun save(docket: Boolean) {
        busy = true
        scope.launch {
            try {
                val saved = api.post("/saved-sales", till.body().put("note", till.note))
                till.clear()
                message = "Sale saved" + if (data.optBoolean("codes")) " — ${saved.text("code")}" else ""
                if (docket) show("/saved-sales/${saved.getInt("id")}/docket", message)
            } catch (e: ApiError) {
                error = e.message
            }
            busy = false
        }
    }

    Column(modifier.imePadding()) {
        LazyColumn(Modifier.weight(1f).padding(horizontal = 12.dp)) {
            item {
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedButton(onClick = { picking = true }, enabled = !locked, modifier = Modifier.weight(1f)) {
                        Text(till.customer?.text("name") ?: "Select a salesman", maxLines = 1)
                    }
                    OutlinedButton(onClick = { savedOpen = true }) { Text("Saved sales") }
                }
                if (message.isNotBlank()) Text(message, fontWeight = FontWeight.SemiBold)
                if (till.cart.isEmpty()) Note("Cart is empty")
            }
            items(till.cart, key = { it.key }) { line ->
                val priced = if (ready) quote?.list("lines")?.getOrNull(till.cart.indexOf(line)) else null
                Panel(Modifier.padding(vertical = 5.dp), onClick = if (locked) null else ({ editing = line })) {
                    Column(Modifier.padding(12.dp)) {
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            ProductPicture(line.item.image, Modifier.size(46.dp))
                            Spacer(Modifier.width(10.dp))
                            Column(Modifier.weight(1f)) {
                                Text(line.name, fontWeight = FontWeight.SemiBold, color = Brand.ink)
                                Text(
                                    "${priced?.let { naira(it.optLong("unit_price")) } ?: line.price.ifBlank { null }?.let { "₦$it" } ?: naira(line.listPrice)} · ${line.detail}",
                                    style = MaterialTheme.typography.bodySmall, color = Brand.muted,
                                )
                            }
                            Text(priced?.let { naira(it.optLong("line_total")) } ?: "…", fontWeight = FontWeight.Bold, color = Brand.ink)
                        }
                        if (!locked) {
                            Row(Modifier.padding(top = 6.dp), verticalAlignment = Alignment.CenterVertically) {
                                fun step(by: Double) {
                                    val next = (line.quantity.toDoubleOrNull() ?: 0.0) + by
                                    if (next > 0) till.cart = till.cart.map { if (it.key == line.key) it.copy(quantity = plain(next)) else it }
                                }
                                FilledTonalIconButton(onClick = { step(-1.0) }, Modifier.size(36.dp)) { Icon(Icons.Filled.Remove, contentDescription = "One less") }
                                Text(line.quantity, Modifier.widthIn(min = 44.dp), textAlign = TextAlign.Center, fontWeight = FontWeight.Bold, fontSize = 17.sp)
                                FilledTonalIconButton(onClick = { step(1.0) }, Modifier.size(36.dp)) { Icon(Icons.Filled.Add, contentDescription = "One more") }
                                Spacer(Modifier.weight(1f))
                                IconButton(onClick = { till.cart = till.cart - line }) { Icon(Icons.Filled.Delete, contentDescription = "Remove ${line.name}", tint = Brand.bad) }
                            }
                        }
                    }
                }
            }
            item {
                if (till.cart.isNotEmpty()) {
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        OutlinedButton(onClick = { till.discountType = if (till.discountType == "percent") "amount" else "percent" }, enabled = !locked) {
                            Text(if (till.discountType == "percent") "%" else "₦")
                        }
                        Field("Discount", till.discount, { till.discount = it }, Modifier.weight(1f), number = true, enabled = !locked)
                    }
                    Field("Sale note (optional)", till.note, { till.note = it }, enabled = !locked)
                    if ((till.customer?.optLong("store_credit") ?: 0) > 0) {
                        Tick("Use store credit (${naira(till.customer!!.optLong("store_credit"))} available)", till.storeCredit) { till.storeCredit = it }
                    }
                    if (till.savedId != null) TextButton(onClick = { till.clear() }) { Text("Clear screen (the saved sale stays)") }
                }
            }
        }
        Column(Modifier.background(Color.White).padding(horizontal = 14.dp, vertical = 10.dp)) {
            ErrorText(error)
            if (ready) {
                val sums = quote!!
                Figure("Subtotal", naira(sums.optLong("subtotal")))
                if (sums.optLong("discount") > 0) Figure("Discount", naira(-sums.optLong("discount")))
                if (sums.optLong("tax") > 0) Figure(sums.text("tax_name"), naira(sums.optLong("tax")))
                Row(Modifier.fillMaxWidth().padding(vertical = 4.dp)) {
                    Text("Total", Modifier.weight(1f), fontWeight = FontWeight.Bold, fontSize = 20.sp)
                    Text(naira(sums.optLong("total")), fontWeight = FontWeight.ExtraBold, fontSize = 22.sp, color = Brand.red)
                }
                if (sums.optLong("store_credit_used") > 0) Figure("To pay", naira(sums.optLong("due")), true)
            }
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                if (!locked) {
                    OutlinedButton(onClick = { withSalesman { save(false) } }, enabled = ready && !busy) { Text("Save") }
                    if (data.optBoolean("dockets")) OutlinedButton(onClick = { withSalesman { save(true) } }, enabled = ready && !busy) { Text("Docket") }
                }
                if (data.optBoolean("canComplete")) {
                    Button(onClick = { withSalesman { paying = true } }, enabled = ready && !busy, modifier = Modifier.weight(1f).height(48.dp), shape = RoundedCornerShape(10.dp)) { Text("Take payment", fontWeight = FontWeight.Bold, fontSize = 16.sp) }
                }
            }
            if (!data.optBoolean("canComplete")) Text("Press Save. The Accountant takes payment and completes it.", style = MaterialTheme.typography.bodySmall)
        }
    }

    editing?.let { line ->
        var quantity by remember(line.key) { mutableStateOf(line.quantity) }
        var price by remember(line.key) { mutableStateOf(line.price.ifBlank { plain(line.listPrice / 100.0) }) }
        FormDialog(line.name, "Update", { editing = null }, onConfirm = {
            if ((quantity.toDoubleOrNull() ?: 0.0) > 0) {
                val changed = price.toDoubleOrNull() != line.listPrice / 100.0
                till.cart = till.cart.map { if (it.key == line.key) it.copy(quantity = quantity, price = if (changed) price else "") else it }
                editing = null
            }
        }) {
            Field("Quantity", quantity, { quantity = it }, number = true)
            Field("Unit price (₦)", price, { price = it }, number = true, enabled = data.optBoolean("canPrice"))
        }
    }
    if (picking) CustomerPicker(api, till, data.optBoolean("canAddCustomer")) { picking = false }
    if (savedOpen) {
        SavedSales(api, till, data, { savedOpen = false }, onLoaded = { savedOpen = false; message = "" })
    }
    if (paying && ready) {
        Payment(api, till, data, quote!!, { paying = false }) { id, number ->
            paying = false
            message = ""
            till.clear()
            show("/sales/$id/receipt", "Sale $number completed")
        }
    }
}

@Composable
private fun Tick(label: String, checked: Boolean, onChange: (Boolean) -> Unit) {
    Row(Modifier.fillMaxWidth().clickable { onChange(!checked) }, verticalAlignment = Alignment.CenterVertically) {
        Checkbox(checked = checked, onCheckedChange = onChange)
        Text(label)
    }
}

@Composable
private fun CustomerPicker(api: Api, till: TillState, canAdd: Boolean, close: () -> Unit) {
    var search by remember { mutableStateOf("") }
    var phone by remember { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    val scope = rememberCoroutineScope()

    fun choose(customer: JSONObject) {
        till.customer = customer
        if (customer.optLong("store_credit") <= 0) till.storeCredit = false
        close()
    }

    FormDialog("Sell to", "Close", close, onConfirm = close) {
        Field("Search salesmen, or type a new name", search, { search = it })
        till.customers
            .filter { search.isBlank() || (it.text("name") + " " + it.text("phone")).contains(search.trim(), ignoreCase = true) }
            .take(30)
            .forEach { customer ->
                ListRow(customer.text("name"), customer.text("phone"), note = if (customer.text("status") == "blocked") "Blocked" else "") { choose(customer) }
            }
        if (canAdd && search.isNotBlank()) {
            Field("Phone (optional)", phone, { phone = it })
            ErrorText(error)
            Button(onClick = {
                scope.launch {
                    try {
                        val added = api.post("/till/customers", JSONObject().put("name", search.trim()).put("phone", phone))
                        till.customers = till.customers + added
                        choose(added)
                    } catch (e: ApiError) {
                        error = e.message
                    }
                }
            }) { Text("Add “${search.trim()}”") }
        }
    }
}

@Composable
private fun SavedSales(api: Api, till: TillState, data: JSONObject, close: () -> Unit, onLoaded: () -> Unit) {
    var list by remember { mutableStateOf<List<JSONObject>?>(null) }
    var code by remember { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var attempt by remember { mutableStateOf(0) }
    val scope = rememberCoroutineScope()
    val codes = data.optBoolean("codes")

    LaunchedEffect(attempt) {
        try {
            list = api.getArray("/saved-sales").objects()
        } catch (e: ApiError) {
            error = e.message
        }
    }

    fun load(saved: JSONObject) {
        if (till.open(saved)) onLoaded()
        else error = "An item in this sale can no longer be sold. Reload the products, or ask for it to be saved again."
    }

    FormDialog("Saved sales", "Close", close, onConfirm = close) {
        ErrorText(error)
        if (codes) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Field("Code, e.g. PS-7K2QM", code, { code = it }, Modifier.weight(1f))
                TextButton(onClick = {
                    scope.launch {
                        try {
                            val found = api.getArray("/saved-sales", mapOf("code" to code)).objects()
                            if (found.isEmpty() || code.isBlank()) error = "No saved sale has that code." else load(found.first())
                        } catch (e: ApiError) {
                            error = e.message
                        }
                    }
                }) { Text("Load") }
            }
        }
        if (list?.isEmpty() == true) Text("No saved sales.")
        list?.forEach { saved ->
            ListRow(
                title = saved.optJSONObject("customer")?.text("name") ?: "Walk-in Customer",
                detail = (if (codes) saved.text("code") + " · " else "") + "Saved by ${saved.text("by")} · ${saved.text("at")}",
                figure = naira(saved.optLong("total")),
            ) { load(saved) }
            if (data.optBoolean("canDelete")) {
                TextButton(onClick = {
                    scope.launch {
                        try {
                            api.delete("/saved-sales/${saved.getInt("id")}")
                            if (till.savedId == saved.getInt("id")) till.clear()
                            attempt++
                        } catch (e: ApiError) {
                            error = e.message
                        }
                    }
                }) { Text("Delete this saved sale") }
            }
        }
    }
}

@Composable
private fun Payment(api: Api, till: TillState, data: JSONObject, quote: JSONObject, close: () -> Unit, done: (Int, String) -> Unit) {
    val methods = data.getJSONArray("methods").strings()
    val tenders = data.getJSONArray("tenders").strings()
    var method by remember { mutableStateOf(if ("Cash" in methods) "Cash" else methods.first()) }
    var paid by remember { mutableStateOf("") }
    var deposit by remember { mutableStateOf(tenders.firstOrNull().orEmpty()) }
    var split by remember { mutableStateOf(listOf(tenders.first() to "", tenders[minOf(1, tenders.size - 1)] to "")) }
    var owing by remember { mutableStateOf(false) }
    var due by remember { mutableStateOf("") }
    var saleDate by remember { mutableStateOf("") }
    var code by remember { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    val credit = owing || method == "Credit Sale"
    val splitting = method == "Split Payment"
    val toPay = quote.optLong("due")
    fun kobo(text: String) = Math.round((text.replace(",", "").toDoubleOrNull() ?: 0.0) * 100)
    val given = when {
        splitting -> split.sumOf { kobo(it.second) }
        paid.isBlank() -> if (credit) 0 else toPay
        else -> kobo(paid)
    }

    FormDialog("Take payment · ${naira(toPay)}", if (busy) "Please wait…" else "Complete sale", close, busy, onConfirm = {
        busy = true
        error = null
        scope.launch {
            try {
                val payments = JSONArray()
                if (splitting) split.forEach { payments.put(JSONObject().put("method", it.first).put("amount", it.second)) }
                val body = till.body()
                    .put("token", till.token)
                    .put("expected_total", quote.optLong("total"))
                    .put("use_store_credit", till.storeCredit)
                    .put("method", method)
                    .put("amount_paid", if (splitting) JSONObject.NULL else paid)
                    .put("deposit_method", deposit)
                    .put("payments", payments)
                    .put("on_credit", credit)
                    .put("due_date", if (credit && due.isNotBlank()) due else JSONObject.NULL)
                    .put("sale_date", saleDate.ifBlank { null } ?: JSONObject.NULL)
                    .put("auth_code", code)
                    .put("note", till.note)
                val sale = api.post("/sales", body)
                done(sale.getInt("id"), sale.text("number"))
            } catch (e: ApiError) {
                error = e.message
            }
            busy = false
        }
    }) {
        ErrorText(error)
        Choice("Payment", methods, method) { method = methods[it] }
        if (method == "Credit Sale") Choice("Paid now by", tenders, deposit) { deposit = tenders[it] }
        if (splitting) {
            split.forEachIndexed { index, (by, amount) ->
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    Choice("By", tenders, by, Modifier.weight(1f)) { chosen -> split = split.mapIndexed { i, row -> if (i == index) tenders[chosen] to row.second else row } }
                    Field("Amount", amount, { typed -> split = split.mapIndexed { i, row -> if (i == index) row.first to typed else row } }, Modifier.weight(1f), number = true)
                }
            }
            TextButton(onClick = { split = split + (tenders.first() to "") }) { Text("+ Add method") }
        } else {
            Field(if (credit) "Paid now (₦, 0 if nothing)" else "Amount paid (₦, blank = exact)", paid, { paid = it }, number = true)
        }
        Figure(if (given < toPay) (if (credit) "Will be owed" else "Balance due") else "Change", naira(Math.abs(given - toPay)), true)
        if (method != "Credit Sale" && "Credit Sale" in methods) Tick("Mark as owing / Credit Sale", owing) { owing = it }
        if (credit) DateButton("Due date", due) { due = it }
        if (credit && data.optBoolean("needsCode")) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                TextButton(onClick = {
                    scope.launch {
                        try {
                            api.post("/till/authorization-code")
                            error = "Code emailed to you."
                        } catch (e: ApiError) {
                            error = e.message
                        }
                    }
                }) { Text("Email me a code") }
                Field("6-digit code", code, { code = it }, Modifier.weight(1f), number = true)
            }
        }
        if (data.optBoolean("canBackdate")) DateButton("Back-date this sale", saleDate) { saleDate = it }
    }
}
