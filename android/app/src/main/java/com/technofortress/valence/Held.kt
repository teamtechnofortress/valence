package com.technofortress.valence

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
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
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONObject
import java.util.UUID

/** Returns & Cancellations: the list, the drinks held for salesmen, and a way to hold unsold drinks. */
@Composable
fun ReturnsScreen(api: Api, session: Session) {
    var mode by remember { mutableStateOf("list") }
    var refresh by remember { mutableStateOf(0) }

    if (mode == "hold") {
        HoldUnsold(api, back = { mode = "list" }, done = { mode = "held"; refresh++ })
        return
    }
    Column(Modifier.fillMaxSize()) {
        Column(Modifier.padding(top = 8.dp)) { Chips(listOf("list" to "Returns", "held" to "Held Loads (Unstocked)"), mode) { mode = it } }
        if (session.can("returns.create")) {
            OutlinedButton(onClick = { mode = "hold" }, modifier = Modifier.fillMaxWidth().padding(horizontal = 12.dp, vertical = 4.dp)) { Text("Hold unsold drinks for a salesman") }
        }
        if (mode == "held") HeldLoads(api, session, refresh) else modules[Tab.Returns]?.let { ModuleScreen(api, it) }
    }
}

/** Unsold drinks kept aside for salesmen: put them back in stock, or mark them sold. */
@Composable
private fun HeldLoads(api: Api, session: Session, refresh: Int) {
    var loads by remember { mutableStateOf<List<JSONObject>>(emptyList()) }
    var problem by remember { mutableStateOf<String?>(null) }
    var message by remember { mutableStateOf<String?>(null) }
    var reload by remember { mutableStateOf(0) }
    var loading by remember { mutableStateOf(true) }
    var asking by remember { mutableStateOf<Pair<JSONObject, String>?>(null) }
    var qty by remember { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()

    LaunchedEffect(refresh, reload) {
        loading = true
        try {
            loads = api.getObject("/returns/held").list("data")
            problem = null
        } catch (e: ApiError) {
            problem = e.message
        }
        loading = false
    }

    asking?.let { (load, action) ->
        FormDialog(
            title = if (action == "stock") "Return to Stock" else "Mark as sold", confirm = "Confirm", busy = busy,
            onDismiss = { asking = null },
            onConfirm = {
                busy = true
                scope.launch {
                    try {
                        message = api.post("/returns/held/${load.getInt("id")}", JSONObject().put("action", action).put("qty", qty.trim()).put("token", UUID.randomUUID().toString())).text("message")
                        problem = null
                        asking = null
                        reload++
                    } catch (e: ApiError) {
                        problem = e.message
                    }
                    busy = false
                }
            },
        ) {
            Text("${load.text("customer")} · ${load.text("name")}", fontWeight = FontWeight.Bold)
            Text(
                if (action == "stock") "They go back into stock. His debt is reduced, or the money goes to his wallet if he had paid."
                else "He sold them. The debt stays until he pays it.",
                fontSize = 13.sp, color = Brand.muted,
            )
            Field("How many (held: ${load.text("remaining")})", qty, { qty = it }, number = true)
            ErrorText(problem)
        }
    }

    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(vertical = 6.dp)) {
        Text(
            "Unsold drinks kept aside for a salesman. They are not in stock, and their value is still on what he owes.",
            Modifier.padding(horizontal = 16.dp, vertical = 4.dp), fontSize = 12.sp, color = Brand.muted,
        )
        message?.let { Text(it, Modifier.padding(horizontal = 16.dp, vertical = 4.dp), color = Brand.good) }
        if (asking == null) ErrorText(problem)
        if (loading) Note("Loading…") else if (loads.isEmpty() && problem == null) Note("Nothing is being held for anyone.")
        loads.forEach { load ->
            Panel(Modifier.padding(horizontal = 12.dp, vertical = 5.dp)) {
                Column(Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    Row {
                        Text("${load.text("customer")} · ${load.text("name")}", Modifier.weight(1f), fontWeight = FontWeight.Bold, color = Brand.ink)
                        Text(load.text("value"), fontWeight = FontWeight.ExtraBold, color = Brand.ink)
                    }
                    Text("Held: ${load.text("remaining")} · ${load.text("sale")} · since ${load.text("held")}", fontSize = 12.sp, color = Brand.muted)
                    if (session.can("returns.create")) {
                        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            Button(onClick = { qty = load.text("remaining"); problem = null; asking = load to "stock" }) { Text("Return to Stock") }
                            OutlinedButton(onClick = { qty = load.text("remaining"); problem = null; asking = load to "sold" }) { Text("Sold") }
                        }
                    }
                }
            }
        }
    }
}

/** Pick the salesman's sale, say how many of each item came back unsold, and keep them aside. */
@Composable
private fun HoldUnsold(api: Api, back: () -> Unit, done: () -> Unit) {
    var sale by remember { mutableStateOf<JSONObject?>(null) }
    BackHandler { if (sale != null) sale = null else back() }

    val chosen = sale
    if (chosen == null) {
        var search by remember { mutableStateOf("") }
        var sales by remember { mutableStateOf<List<JSONObject>>(emptyList()) }
        var problem by remember { mutableStateOf<String?>(null) }
        LaunchedEffect(search) {
            delay(250)
            try {
                sales = api.getObject("/returns/sales", mapOf("q" to search)).list("data")
                problem = null
            } catch (e: ApiError) {
                problem = e.message
            }
        }
        Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState())) {
            Text("Hold unsold drinks", Modifier.padding(16.dp, 12.dp, 16.dp, 0.dp), fontWeight = FontWeight.ExtraBold, fontSize = 18.sp, color = Brand.ink)
            Text("Pick the sale he took them on.", Modifier.padding(horizontal = 16.dp), fontSize = 12.sp, color = Brand.muted)
            SearchBox("Sale number, customer name or phone", search) { search = it }
            ErrorText(problem)
            sales.forEach { row ->
                ListRow(
                    row.text("customer"), "${row.text("number")} · ${row.text("date")}", row.text("total"),
                    if (row.text("owing").isNotEmpty()) "Owing ${row.text("owing")}" else "", onClick = { sale = row },
                )
            }
            if (sales.isEmpty() && problem == null) Note("No sale found.")
            OutlinedButton(onClick = back, modifier = Modifier.padding(16.dp)) { Text("Back") }
        }
        return
    }

    var items by remember { mutableStateOf<List<JSONObject>>(emptyList()) }
    var amounts by remember { mutableStateOf<Map<Int, String>>(emptyMap()) }
    var problem by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    LaunchedEffect(chosen) {
        try {
            items = api.getObject("/returns/sales/${chosen.getInt("id")}").list("items")
        } catch (e: ApiError) {
            problem = e.message
        }
    }
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
        Text("${chosen.text("customer")} · ${chosen.text("number")}", fontWeight = FontWeight.ExtraBold, fontSize = 18.sp, color = Brand.ink)
        Text(
            "How many came back unsold? Stock does not change and his debt stays the same. You can put them back in stock later from Held Loads.",
            fontSize = 12.sp, color = Brand.muted,
        )
        items.forEach { item ->
            val id = item.getInt("id")
            Field(
                "${item.text("name")} (taken ${item.text("sold")}, can hold ${item.text("left")})", amounts[id].orEmpty(),
                { amounts = amounts + (id to it) }, number = true, enabled = item.text("left") != "0",
            )
        }
        ErrorText(problem)
        Button(
            enabled = !busy && amounts.values.any { it.isNotBlank() }, modifier = Modifier.fillMaxWidth(),
            onClick = {
                busy = true
                problem = null
                scope.launch {
                    try {
                        val qty = JSONObject()
                        amounts.forEach { (id, value) -> if (value.isNotBlank()) qty.put(id.toString(), value.trim()) }
                        api.post("/returns/hold", JSONObject().put("sale", chosen.getInt("id")).put("qty", qty))
                        done()
                    } catch (e: ApiError) {
                        problem = e.message
                    }
                    busy = false
                }
            },
        ) { Text("Hold these for him") }
        OutlinedButton(onClick = { sale = null }, modifier = Modifier.fillMaxWidth()) { Text("Pick another sale") }
    }
}
