package com.technofortress.valence

import android.Manifest
import android.os.Build
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.Image
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.material.icons.filled.Add
import androidx.compose.material3.FilterChipDefaults
import androidx.compose.material3.FloatingActionButton
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.TrendingUp
import androidx.compose.material.icons.automirrored.filled.Undo
import androidx.compose.material.icons.filled.AccountBalanceWallet
import androidx.compose.material.icons.filled.AddShoppingCart
import androidx.compose.material.icons.filled.BarChart
import androidx.compose.material.icons.filled.Email
import androidx.compose.material.icons.filled.Inventory2
import androidx.compose.material.icons.filled.Lock
import androidx.compose.material.icons.filled.Payments
import androidx.compose.material.icons.filled.Receipt
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material.icons.filled.ShoppingCart
import androidx.compose.material.icons.filled.Visibility
import androidx.compose.material.icons.filled.VisibilityOff
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.unit.sp
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.lazy.grid.itemsIndexed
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

    Column(Modifier.fillMaxSize().background(Color.White).imePadding().verticalScroll(rememberScrollState()).statusBarsPadding(), horizontalAlignment = Alignment.CenterHorizontally) {
        Column(Modifier.widthIn(max = 460.dp).fillMaxWidth()) {
            Row(Modifier.padding(horizontal = 18.dp, vertical = 14.dp), verticalAlignment = Alignment.CenterVertically) {
                Image(painterResource(R.drawable.logo), contentDescription = null, Modifier.size(52.dp))
                Spacer(Modifier.width(10.dp))
                Column(Modifier.weight(1f)) {
                    Text("VALENCE", fontWeight = FontWeight.ExtraBold, fontSize = 22.sp, color = Brand.red)
                    Text("ENTERPRISES", fontSize = 11.sp, letterSpacing = 3.sp, color = Brand.muted)
                }
                Image(painterResource(R.drawable.coca_cola), contentDescription = "Coca-Cola", Modifier.height(34.dp))
                Spacer(Modifier.width(6.dp))
                Text("MDP", fontWeight = FontWeight.ExtraBold, fontSize = 18.sp, color = Brand.ink)
            }
            Image(
                painterResource(R.drawable.drinks), contentDescription = null,
                Modifier.fillMaxWidth().padding(horizontal = 12.dp).clip(RoundedCornerShape(14.dp)), contentScale = ContentScale.FillWidth,
            )
            Column(Modifier.padding(horizontal = 20.dp, vertical = 18.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                if (challenge == null) {
                    Text("Email / Username", fontWeight = FontWeight.Bold)
                    LoginField("Enter your email or username", identifier, Icons.Filled.Email) { identifier = it }
                    Text("Password", fontWeight = FontWeight.Bold)
                    LoginField("Enter your password", password, Icons.Filled.Lock, secret = true) { password = it }
                } else {
                    Text("A 6-digit code has been emailed to you.")
                    LoginField("Code", code, Icons.Filled.Lock, number = true) { code = it }
                }
                ErrorText(error)
                Button(
                    onClick = ::submit, enabled = !busy,
                    modifier = Modifier.fillMaxWidth().height(54.dp),
                    shape = RoundedCornerShape(14.dp),
                    colors = ButtonDefaults.buttonColors(containerColor = Color(0xFFD71920)),
                ) { Text(if (busy) "PLEASE WAIT…" else "SIGN IN TO DASHBOARD", fontWeight = FontWeight.ExtraBold, fontSize = 16.sp) }
                if (challenge != null) TextButton(onClick = { challenge = null; code = "" }) { Text("Start again") }
            }
        }
    }
}

@Composable
private fun LoginField(placeholder: String, value: String, icon: ImageVector, secret: Boolean = false, number: Boolean = false, onChange: (String) -> Unit) {
    var shown by remember { mutableStateOf(false) }
    OutlinedTextField(
        value = value, onValueChange = onChange, singleLine = true,
        placeholder = { Text(placeholder) },
        leadingIcon = { Icon(icon, contentDescription = null, tint = Brand.muted) },
        trailingIcon = if (secret) {
            { IconButton(onClick = { shown = !shown }) { Icon(if (shown) Icons.Filled.VisibilityOff else Icons.Filled.Visibility, contentDescription = "Show or hide password") } }
        } else null,
        visualTransformation = if (secret && !shown) PasswordVisualTransformation() else VisualTransformation.None,
        keyboardOptions = KeyboardOptions(keyboardType = when { secret -> KeyboardType.Password; number -> KeyboardType.Number; else -> KeyboardType.Text }),
        shape = RoundedCornerShape(12.dp),
        colors = OutlinedTextFieldDefaults.colors(focusedBorderColor = Brand.red),
        modifier = Modifier.fillMaxWidth(),
    )
}

private val tiles = listOf(
    listOf(Color(0xFFC8102E), Color(0xFFEF4B5F)),
    listOf(Color(0xFFF57C00), Color(0xFFFFB04A)),
    listOf(Color(0xFF18864B), Color(0xFF3FBF7F)),
    listOf(Color(0xFF1565C0), Color(0xFF4F9BEF)),
    listOf(Color(0xFF7B1FA2), Color(0xFFB65FD6)),
    listOf(Color(0xFF00838F), Color(0xFF3DBFCB)),
)

private fun cardIcon(title: String): ImageVector = when {
    title.contains("owed", true) || title.contains("debt", true) -> Icons.Filled.AccountBalanceWallet
    title.contains("return", true) -> Icons.AutoMirrored.Filled.Undo
    title.contains("profit", true) -> Icons.AutoMirrored.Filled.TrendingUp
    title.contains("revenue", true) || title.contains("money", true) || title.contains("received", true) -> Icons.Filled.Payments
    title.contains("sales", true) || title.contains("sold", true) -> Icons.Filled.ShoppingCart
    title.contains("expense", true) -> Icons.Filled.Receipt
    title.contains("product", true) || title.contains("stock", true) -> Icons.Filled.Inventory2
    else -> Icons.Filled.BarChart
}

@Composable
fun DashboardScreen(api: Api, session: Session, go: (Tab) -> Unit) {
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
        contentPadding = androidx.compose.foundation.layout.PaddingValues(vertical = 12.dp),
    ) {
        item(span = { GridItemSpan(maxLineSpan) }) {
            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                Row(
                    Modifier.fillMaxWidth().clip(RoundedCornerShape(12.dp)).background(Brush.horizontalGradient(listOf(Brand.deep, Brand.red))).padding(horizontal = 20.dp, vertical = 18.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(session.business, Modifier.weight(1f), color = Color.White, fontWeight = FontWeight.ExtraBold, fontSize = 22.sp)
                    Column(horizontalAlignment = Alignment.End) {
                        Text(session.name, color = Color.White, fontWeight = FontWeight.Bold)
                        Text(session.role, color = Color.White.copy(alpha = 0.85f), fontSize = 12.sp)
                    }
                }
                Image(
                    painterResource(R.drawable.drinks), contentDescription = null,
                    Modifier.fillMaxWidth().height(96.dp).clip(RoundedCornerShape(12.dp)).background(Color.White), contentScale = ContentScale.Crop,
                )
                Text(
                    "Welcome back, ${session.name}! ${loaded.text("date")}" + if (loaded.optBoolean("own_only")) " · showing your own sales only" else "",
                    color = Brand.muted, fontSize = 13.sp,
                )
                Row(horizontalArrangement = Arrangement.spacedBy(10.dp), verticalAlignment = Alignment.CenterVertically) {
                    if (session.can("sales.create", "sales.complete")) {
                        Button(onClick = { go(Tab.Sell) }, shape = RoundedCornerShape(8.dp)) { Icon(Icons.Filled.AddShoppingCart, null, Modifier.size(18.dp)); Spacer(Modifier.width(6.dp)); Text("New Sale") }
                    }
                    if (session.can("products.view")) {
                        OutlinedButton(onClick = { go(Tab.Products) }, shape = RoundedCornerShape(8.dp)) { Text("Products") }
                    }
                    Spacer(Modifier.weight(1f))
                    IconButton(onClick = { attempt++ }) { Icon(Icons.Filled.Refresh, contentDescription = "Refresh", tint = Brand.muted) }
                }
                ErrorText(error)
            }
        }
        for (section in loaded.list("sections")) {
            item(span = { GridItemSpan(maxLineSpan) }) { Text(section.text("title"), fontSize = 19.sp, fontWeight = FontWeight.Bold, color = Brand.ink, modifier = Modifier.padding(top = 4.dp)) }
            itemsIndexed(section.list("cards")) { index, card ->
                val colours = tiles[index % tiles.size]
                val hasRows = card.list("rows").isNotEmpty()
                val shape = RoundedCornerShape(12.dp)
                Panel(Modifier.let { if (hasRows) it else it.clip(shape).background(Brush.linearGradient(colours)) }, onClick = null, plain = !hasRows) {
                    Column(Modifier.padding(16.dp)) {
                        Row(verticalAlignment = Alignment.Top) {
                            Box(Modifier.size(42.dp).clip(CircleShape).background(if (hasRows) colours[0] else Color.White.copy(alpha = 0.25f)), contentAlignment = Alignment.Center) {
                                Icon(cardIcon(card.text("title")), contentDescription = null, tint = Color.White, modifier = Modifier.size(23.dp))
                            }
                            Spacer(Modifier.width(12.dp))
                            Column(Modifier.weight(1f)) {
                                Text(card.text("title"), color = if (hasRows) Brand.muted else Color.White.copy(alpha = 0.9f), fontSize = 13.sp)
                                Text(card.text("value"), fontSize = 25.sp, fontWeight = FontWeight.ExtraBold, color = if (hasRows) Brand.ink else Color.White)
                                Text(card.text("note"), fontSize = 12.sp, color = if (hasRows) Brand.muted else Color.White.copy(alpha = 0.85f))
                            }
                        }
                        val rows = card.list("rows")
                        if (rows.isNotEmpty()) HorizontalDivider(Modifier.padding(vertical = 8.dp), color = Brand.line)
                        rows.take(5).forEach {
                            Row(Modifier.padding(vertical = 3.dp)) {
                                Column(Modifier.weight(1f)) {
                                    Text(it.text("name"), fontSize = 13.sp, color = Brand.ink)
                                    if (it.text("detail").isNotBlank()) Text(it.text("detail"), fontSize = 12.sp, color = Brand.muted)
                                }
                                Text(it.text("value"), fontWeight = FontWeight.Bold, fontSize = 13.sp)
                            }
                        }
                        if (rows.size > 5) Text("and ${rows.size - 5} more", fontSize = 12.sp, color = Brand.muted)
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
    var category by remember { mutableStateOf("") }
    var adding by remember { mutableStateOf(false) }
    var viewing by remember { mutableStateOf<Int?>(null) }
    var refresh by remember { mutableStateOf(0) }
    var options by remember { mutableStateOf(JSONObject()) }
    val categories = options.list("categories")

    Column {
        SearchBox("Search by name, SKU or barcode", search) { search = it }
        Row(Modifier.horizontalScroll(rememberScrollState()).padding(horizontal = 12.dp), horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
            FilterChip(selected = category.isEmpty() && !lowOnly, onClick = { category = ""; lowOnly = false }, label = { Text("All") }, colors = chipColors())
            FilterChip(selected = lowOnly, onClick = { lowOnly = !lowOnly }, label = { Text("Low stock") }, colors = chipColors())
            categories.forEach {
                val id = it.getInt("id").toString()
                FilterChip(selected = category == id, onClick = { category = if (category == id) "" else id }, label = { Text(it.text("name")) }, colors = chipColors())
            }
        }
        Box(Modifier.weight(1f)) {
            PagedList(
                api, "/products", mapOf("q" to search, "status" to if (lowOnly) "low" else "", "category" to category), refresh,
                onPage = { options = it }, columns = 2,
            ) { product ->
                Panel(onClick = { viewing = product.getInt("id") }) {
                    Column(Modifier.padding(10.dp), verticalArrangement = Arrangement.spacedBy(3.dp)) {
                        Box {
                            ProductPicture(product.text("image").ifBlank { null }, Modifier.fillMaxWidth().height(110.dp))
                            val low = product.text("stock").trim().let { it == "0" || it.startsWith("0 ") }
                            if (low) Text("OUT", Modifier.align(Alignment.TopEnd).background(Brand.bad, RoundedCornerShape(6.dp)).padding(horizontal = 6.dp, vertical = 2.dp), color = Color.White, fontSize = 10.sp, fontWeight = FontWeight.Bold)
                        }
                        Text(product.text("name"), fontWeight = FontWeight.SemiBold, color = Brand.ink, maxLines = 2, minLines = 2, fontSize = 14.sp)
                        Text(listOf(product.text("sku"), product.text("category")).filter(String::isNotBlank).joinToString(" · "), fontSize = 11.sp, color = Brand.muted, maxLines = 1)
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            Text(product.text("price"), Modifier.weight(1f), color = Brand.red, fontWeight = FontWeight.ExtraBold, fontSize = 15.sp)
                            Text("Stock ${product.text("stock")}", fontSize = 11.sp, color = Brand.muted)
                        }
                    }
                }
            }
            if (session.can("products.create")) {
                FloatingActionButton(onClick = { adding = true }, Modifier.align(Alignment.BottomEnd).padding(16.dp), containerColor = Brand.red, contentColor = Color.White) {
                    Icon(Icons.Filled.Add, contentDescription = "Add product")
                }
            }
        }
    }
    if (adding) AddProduct(api, options, { adding = false }) { adding = false; refresh++ }
    viewing?.let { id -> ProductDetail(api, session, options, id, { viewing = null }) { viewing = null; refresh++ } }
}

@Composable
private fun chipColors() = FilterChipDefaults.filterChipColors(selectedContainerColor = Brand.red, selectedLabelColor = Color.White)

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
    var packSize by remember { mutableStateOf("") }
    var scanning by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    var picture by remember { mutableStateOf<android.net.Uri?>(null) }
    val scope = rememberCoroutineScope()
    val context = androidx.compose.ui.platform.LocalContext.current
    val chooser = rememberLauncherForActivityResult(ActivityResultContracts.GetContent()) { picture = it ?: picture }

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
                if (packSize.isNotBlank()) body.put("purchase_pack_size", packSize.trim()).put("purchase_pack_unit", "Carton")
                if (expiry.isNotBlank()) body.put("expiry_date", expiry)
                if (bulkUnit.isNotBlank()) {
                    body.put("allow_bulk_sale", true)
                        .put("bulk_unit", JSONArray().put(bulkUnit))
                        .put("units_per_bulk", JSONArray().put(per))
                        .put("bulk_price", JSONArray().put(bulkPrice))
                }
                val created = api.post("/products", body)
                picture?.let { chosen ->
                    // The product exists now. If the picture fails the user is told, and can add it again from the website.
                    try {
                        val jpeg = shrinkPicture(context, chosen)
                        api.upload("/products/${created.getJSONObject("data").getInt("id")}/image", "image", jpeg, "product.jpg", "image/jpeg")
                    } catch (e: ApiError) {
                        error = "The product was saved, but its picture was not: ${e.message}"
                        busy = false
                        return@launch
                    }
                }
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
            Box(Modifier.size(72.dp).clickable { chooser.launch("image/*") }) {
                val bitmap = remember(picture) { picture?.let { runCatching { shrinkBitmap(context, it, 200) }.getOrNull() } }
                if (bitmap != null) {
                    Image(bitmap.asImageBitmap(), null, Modifier.fillMaxSize().clip(RoundedCornerShape(8.dp)), contentScale = ContentScale.Crop)
                } else {
                    ProductPicture(null, Modifier.fillMaxSize())
                }
            }
            Spacer(Modifier.width(12.dp))
            TextButton(onClick = { chooser.launch("image/*") }) { Text(if (picture == null) "Add a picture" else "Change picture") }
        }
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
        Field("Bought in cartons of (leave empty if bought the way it is sold)", packSize, { packSize = it }, number = true)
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
        SearchBox("Search number, salesman or staff", search) { search = it }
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
    var type by remember { mutableStateOf("salesman") }

    Column {
        Row(Modifier.padding(horizontal = 12.dp, vertical = 4.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            FilterChip(selected = type == "salesman", onClick = { type = "salesman" }, label = { Text("Salesmen") }, colors = chipColors())
            FilterChip(selected = type == "customer", onClick = { type = "customer" }, label = { Text("Customers") }, colors = chipColors())
        }
        SearchBox("Search by name, phone or ID", search) { search = it }
        if (session.can("customers.create")) {
            Button(onClick = { adding = true }, modifier = Modifier.padding(horizontal = 12.dp)) { Text("Add $type") }
        }
        PagedList(api, "/customers", mapOf("q" to search, "type" to type), refresh) {
            ListRow(
                title = it.text("name"),
                detail = listOf(it.text("code"), it.text("phone")).filter(String::isNotBlank).joinToString(" · "),
                figure = it.text("owes").let { owes -> if (owes.isBlank()) "" else "Owes $owes" },
                note = if (it.text("status") == "blocked") "Blocked" else "",
            ) { open = it.getInt("id") }
        }
    }
    open?.let { CustomerDetail(api, it) { open = null } }
    if (adding) AddCustomer(api, type, { adding = false }) { adding = false; refresh++ }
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

    FormDialog(customer?.text("name") ?: "Details", "Close", close, onConfirm = close) {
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
private fun AddCustomer(api: Api, type: String, close: () -> Unit, saved: () -> Unit) {
    var name by remember { mutableStateOf("") }
    var phone by remember { mutableStateOf("") }
    var email by remember { mutableStateOf("") }
    var address by remember { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    FormDialog("Add $type", "Save", close, busy, onConfirm = {
        busy = true
        scope.launch {
            try {
                api.post("/customers", JSONObject().put("name", name).put("phone", phone).put("email", email).put("address", address).put("type", type))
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
