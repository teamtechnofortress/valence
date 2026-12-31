package com.technofortress.valence

import androidx.compose.material3.Icon
import androidx.compose.material3.ExtendedFloatingActionButton
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.Icons
import androidx.compose.foundation.layout.Box
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.FilterChip
import androidx.compose.material3.FilterChipDefaults
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import kotlinx.coroutines.launch
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import org.json.JSONObject
import java.time.LocalDate

/** A website menu list the app shows read-only: where it comes from and what can be searched. */
class Module(val path: String, val searchHint: String? = null)

/** Menu items that open the website page instead of a screen of their own. */
val webPages = mapOf(
    Tab.StockCount to "/stock-reconciliation/create",
    Tab.PurchaseOrders to "/purchase-orders",
    Tab.Prices to "/price-overview",
    Tab.Team to "/users",
    Tab.Roles to "/roles",
    Tab.Logs to "/logs",
    Tab.MyAccount to "/my-account",
    Tab.Settings to "/settings",
)

val modules = mapOf(
    Tab.Saved to Module("/saved"),
    Tab.Returns to Module("/returns", "Search return #, sale # or customer"),
    Tab.Credits to Module("/credits", "Search customer, sale # or debt"),
    Tab.Register to Module("/registers"),
    Tab.Categories to Module("/categories", "Search categories"),
    Tab.Adjustments to Module("/stock-adjustments"),
    Tab.Damaged to Module("/damaged-stock", "Search damaged products"),
    Tab.Batches to Module("/batches", "Search product or batch"),
    Tab.Crates to Module("/crates", "Search customer"),
    Tab.Deliveries to Module("/deliveries", "Search customer"),
    Tab.Purchases to Module("/purchases", "Search purchase or invoice #"),
    Tab.Suppliers to Module("/suppliers", "Search suppliers"),
)

private fun toneColour(tone: String): Color = when (tone) {
    "ok" -> Brand.good
    "bad" -> Brand.bad
    "plan" -> Color(0xFFF57C00)
    else -> Brand.muted
}

@Composable
fun FigureTile(label: String, value: String, colour: Color, modifier: Modifier) {
    Column(modifier.clip(RoundedCornerShape(12.dp)).background(colour).padding(12.dp)) {
        Text(label, color = Color.White.copy(alpha = 0.9f), fontSize = 11.sp, maxLines = 2)
        Text(value, color = Color.White, fontWeight = FontWeight.ExtraBold, fontSize = 17.sp, maxLines = 1)
    }
}

@Composable
fun Chips(options: List<Pair<String, String>>, selected: String, pick: (String) -> Unit) {
    Row(Modifier.horizontalScroll(rememberScrollState()).padding(horizontal = 12.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        options.forEach { (key, label) ->
            FilterChip(
                selected = selected == key, onClick = { pick(key) }, label = { Text(label) },
                colors = FilterChipDefaults.filterChipColors(selectedContainerColor = Brand.red, selectedLabelColor = Color.White),
            )
        }
    }
}

/** One row of a list: title and figure, sub line and badge, then detail lines. */
@Composable
fun ListCard(row: JSONObject, onClick: (() -> Unit)? = null) {
    val tag = row.text("tag")
    val bold = row.optBoolean("bold")
    Panel(Modifier.padding(horizontal = 12.dp, vertical = 5.dp), onClick = onClick) {
        Column(Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(3.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(row.text("title"), Modifier.weight(1f), fontWeight = FontWeight.Bold, color = Brand.ink)
                if (row.text("right").isNotEmpty()) Text(row.text("right"), fontWeight = FontWeight.ExtraBold, color = Brand.ink)
            }
            if (row.text("sub").isNotEmpty() || tag.isNotEmpty()) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Text(row.text("sub"), Modifier.weight(1f), fontSize = 12.sp, color = Brand.muted)
                    if (tag.isNotEmpty()) {
                        val colour = toneColour(row.text("tone"))
                        Text(
                            tag, Modifier.background(colour.copy(alpha = 0.14f), RoundedCornerShape(20.dp)).padding(horizontal = 10.dp, vertical = 2.dp),
                            color = colour, fontSize = 11.sp, fontWeight = FontWeight.Bold,
                        )
                    }
                }
            }
            row.optJSONArray("lines")?.strings()?.forEach {
                Text(it, fontSize = 12.sp, color = if (bold) Brand.ink else Brand.muted, fontWeight = if (bold) FontWeight.Bold else FontWeight.Normal)
            }
        }
    }
}

/** Any of the website's daily lists, read-only: search, filter chips, summary tiles and the rows. */
@Composable
fun ModuleScreen(api: Api, module: Module, canAdd: Boolean = false) {
    var search by remember { mutableStateOf("") }
    var chip by remember { mutableStateOf("") }
    var chips by remember { mutableStateOf<JSONObject?>(null) }
    var cards by remember { mutableStateOf<List<JSONObject>>(emptyList()) }
    var buying by remember { mutableStateOf(false) }
    var refresh by remember { mutableStateOf(0) }

    if (buying) {
        NewPurchase(api, { buying = false }) { buying = false; refresh++ }
        return
    }

    Box(Modifier.fillMaxSize()) {
    Column(Modifier.fillMaxSize()) {
        module.searchHint?.let { SearchBox(it, search) { text -> search = text } }
        chips?.let { setup ->
            val options = setup.list("options").map { it.text("key") to it.text("label") }
            if (options.isNotEmpty()) {
                val all = setup.optBoolean("all")
                val shown = if (all) listOf("" to "All") + options else options
                Chips(shown, chip.ifEmpty { shown.first().first }) { chip = if (all && it == "") "" else it }
            }
        }
        val param = chips?.text("param") ?: "status"
        PagedList(
            api, module.path, mapOf("q" to search, param to chip), refresh,
            onPage = { json ->
                chips = json.optJSONObject("chips")
                cards = json.list("cards")
            },
            header = {
                if (cards.isNotEmpty()) {
                    Row(Modifier.padding(horizontal = 12.dp, vertical = 6.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        val colours = listOf(Color(0xFF1565C0), Brand.red)
                        cards.take(2).forEachIndexed { i, card -> FigureTile(card.text("label"), card.text("value"), colours[i], Modifier.weight(1f)) }
                    }
                }
            },
        ) { row -> ListCard(row) }
    }
    if (canAdd && module.path == "/purchases") {
        ExtendedFloatingActionButton(
            onClick = { buying = true }, modifier = Modifier.align(Alignment.BottomEnd).padding(16.dp),
            containerColor = Brand.red, contentColor = Color.White,
            icon = { Icon(Icons.Filled.Add, contentDescription = null) }, text = { Text("New purchase") },
        )
    }
    }
}

/** The reports the website offers; pick one to see it for today, this week, this month or last month. */
@Composable
fun ReportsScreen(api: Api) {
    var open by remember { mutableStateOf<JSONObject?>(null) }
    open?.let {
        ReportView(api, it.text("id"), it.text("title")) { open = null }
        return
    }
    var reports by remember { mutableStateOf<List<JSONObject>>(emptyList()) }
    var problem by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(Unit) {
        try {
            reports = api.getObject("/reports").list("data")
        } catch (e: ApiError) {
            problem = e.message
        }
    }
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(vertical = 6.dp)) {
        problem?.let { Text(it, Modifier.padding(16.dp), color = Brand.bad) }
        reports.forEach { report ->
            ListCard(JSONObject().put("title", report.text("title")).put("sub", report.text("sub")), onClick = { open = report })
        }
    }
}

@Composable
private fun ReportView(api: Api, key: String, title: String, back: () -> Unit) {
    BackHandler(onBack = back)
    var period by remember { mutableStateOf("today") }
    var report by remember { mutableStateOf<JSONObject?>(null) }
    var problem by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(true) }

    LaunchedEffect(key, period) {
        busy = true
        problem = null
        val today = LocalDate.now()
        val (from, to) = when (period) {
            "week" -> today.minusDays(((today.dayOfWeek.value + 6) % 7).toLong()) to today
            "month" -> today.withDayOfMonth(1) to today
            "last" -> today.minusMonths(1).withDayOfMonth(1) to today.withDayOfMonth(1).minusDays(1)
            else -> today to today
        }
        try {
            report = api.getObject("/reports/$key", mapOf("from" to from.toString(), "to" to to.toString()))
        } catch (e: ApiError) {
            problem = e.message
        }
        busy = false
    }

    Column(Modifier.fillMaxSize()) {
        Text(title, Modifier.padding(horizontal = 16.dp, vertical = 8.dp), fontWeight = FontWeight.ExtraBold, fontSize = 18.sp, color = Brand.ink)
        Chips(listOf("today" to "Today", "week" to "This week", "month" to "This month", "last" to "Last month"), period) { period = it }
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(vertical = 8.dp)) {
            problem?.let { Text(it, Modifier.padding(16.dp), color = Brand.bad) }
            if (busy) Text("Loading…", Modifier.padding(16.dp), color = Brand.muted)
            report?.takeIf { !busy }?.let { data ->
                Text("${data.text("from")} to ${data.text("to")}", Modifier.padding(horizontal = 16.dp), fontSize = 12.sp, color = Brand.muted)
                data.optJSONArray("notes")?.strings()?.forEach { Text(it, Modifier.padding(horizontal = 16.dp, vertical = 4.dp), fontSize = 12.sp, color = Brand.muted) }
                val colours = listOf(Color(0xFF1565C0), Brand.red, Brand.good, Color(0xFFF57C00))
                data.list("cards").chunked(2).forEachIndexed { r, pair ->
                    Row(Modifier.padding(horizontal = 12.dp, vertical = 4.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        pair.forEachIndexed { i, card -> FigureTile(card.text("label"), card.text("value"), colours[(r * 2 + i) % colours.size], Modifier.weight(1f)) }
                        if (pair.size == 1) Column(Modifier.weight(1f)) {}
                    }
                }
                data.list("sections").forEach { section ->
                    Text(section.text("title"), Modifier.padding(start = 16.dp, top = 14.dp, bottom = 4.dp), fontWeight = FontWeight.Bold, color = Brand.ink)
                    val rows = section.list("rows")
                    if (rows.isEmpty()) Text(section.text("empty"), Modifier.padding(horizontal = 16.dp), fontSize = 12.sp, color = Brand.muted)
                    rows.forEach { ListCard(it) }
                }
            }
        }
    }
}

/** Expenses wait for the Owner's approval; the Owner approves or rejects right in the list. */
@Composable
fun ExpensesScreen(api: Api, session: Session) {
    var chip by remember { mutableStateOf("") }
    var chips by remember { mutableStateOf<JSONObject?>(null) }
    var cards by remember { mutableStateOf<List<JSONObject>>(emptyList()) }
    var refresh by remember { mutableStateOf(0) }
    var problem by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()

    fun decide(id: Int, approve: Boolean) {
        busy = true
        problem = null
        scope.launch {
            try {
                api.post("/expenses/$id/" + if (approve) "approve" else "reject")
                refresh++
            } catch (e: ApiError) {
                problem = e.message
            }
            busy = false
        }
    }

    Column(Modifier.fillMaxSize()) {
        chips?.let { setup ->
            val options = setup.list("options").map { it.text("key") to it.text("label") }
            if (options.isNotEmpty()) Chips(listOf("" to "All") + options, chip) { chip = it }
        }
        ErrorText(problem)
        PagedList(
            api, "/expenses", mapOf("category" to chip), refresh,
            onPage = { json -> chips = json.optJSONObject("chips"); cards = json.list("cards") },
            header = {
                if (cards.isNotEmpty()) {
                    Row(Modifier.padding(horizontal = 12.dp, vertical = 6.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        val colours = listOf(Color(0xFFF57C00), Brand.red)
                        cards.take(2).forEachIndexed { i, card -> FigureTile(card.text("label"), card.text("value"), colours[i], Modifier.weight(1f)) }
                    }
                }
            },
        ) { row ->
            Column {
                ListCard(row)
                if (session.owner && row.optBoolean("can_decide")) {
                    Row(Modifier.padding(horizontal = 16.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        androidx.compose.material3.Button(enabled = !busy, onClick = { decide(row.getInt("id"), true) }) { Text("Approve") }
                        androidx.compose.material3.OutlinedButton(enabled = !busy, onClick = { decide(row.getInt("id"), false) }) { Text("Reject") }
                    }
                }
            }
        }
    }
}
