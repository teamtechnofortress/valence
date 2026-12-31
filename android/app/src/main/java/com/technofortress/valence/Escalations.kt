package com.technofortress.valence

import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material3.Button
import androidx.compose.material3.Checkbox
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExtendedFloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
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
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.launch
import org.json.JSONObject

/** Reports & Escalations: what staff report officially, and what the Manager and Owner did about it. */
@Composable
fun EscalationsScreen(api: Api) {
    var mode by remember { mutableStateOf("list") }
    var open by remember { mutableStateOf(0) }
    var refresh by remember { mutableStateOf(0) }

    when (mode) {
        "new" -> NewReport(api, { mode = "list" }) { mode = "list"; refresh++ }
        "detail" -> ReportDetail(api, open) { mode = "list"; refresh++ }
        else -> ReportList(api, refresh, { mode = "new" }) { open = it; mode = "detail" }
    }
}

@Composable
private fun ReportList(api: Api, refresh: Int, add: () -> Unit, openReport: (Int) -> Unit) {
    var chips by remember { mutableStateOf<JSONObject?>(null) }
    var cards by remember { mutableStateOf<List<JSONObject>>(emptyList()) }
    var chip by remember { mutableStateOf("") }

    Box(Modifier.fillMaxSize()) {
        Column(Modifier.fillMaxSize()) {
            chips?.let { setup ->
                val options = listOf("" to "All") + setup.list("options").map { it.text("key") to it.text("label") }
                Chips(options, chip) { chip = it }
            }
            PagedList(
                api, "/escalations", mapOf("status" to chip), refresh,
                onPage = { json -> chips = json.optJSONObject("chips"); cards = json.list("cards") },
                header = {
                    if (cards.isNotEmpty()) {
                        Row(Modifier.padding(horizontal = 12.dp, vertical = 6.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            val colours = listOf(Color(0xFF1565C0), Brand.red)
                            cards.take(2).forEachIndexed { i, card -> FigureTile(card.text("label"), card.text("value"), colours[i], Modifier.weight(1f)) }
                        }
                    }
                },
            ) { row -> ListCard(row) { openReport(row.getInt("id")) } }
        }
        ExtendedFloatingActionButton(
            onClick = add, modifier = Modifier.align(Alignment.BottomEnd).padding(16.dp),
            containerColor = Brand.red, contentColor = Color.White,
            icon = { Icon(Icons.Filled.Add, contentDescription = null) }, text = { Text("New report") },
        )
    }
}

@Composable
private fun TextArea(label: String, value: String, onChange: (String) -> Unit) {
    OutlinedTextField(value, onChange, Modifier.fillMaxWidth(), label = { Text(label) }, minLines = 4, maxLines = 8)
}

@Composable
private fun NewReport(api: Api, close: () -> Unit, saved: () -> Unit) {
    BackHandler(onBack = close)
    var options by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    var title by remember { mutableStateOf("") }
    var category by remember { mutableStateOf<JSONObject?>(null) }
    var priority by remember { mutableStateOf<JSONObject?>(null) }
    var date by remember { mutableStateOf("") }
    var location by remember { mutableStateOf("") }
    var description by remember { mutableStateOf("") }
    var ownerOnly by remember { mutableStateOf(false) }
    var recorded by remember { mutableStateOf<Int?>(null) }
    var sent by remember { mutableStateOf(0) }
    val files = remember { mutableStateListOf<android.net.Uri>() }
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val chooser = rememberLauncherForActivityResult(ActivityResultContracts.GetMultipleContents()) { chosen ->
        files.addAll(chosen.filterNot { it in files }.take(5 - files.size))
    }

    LaunchedEffect(Unit) {
        try {
            val json = api.getObject("/escalations/options")
            options = json
            date = json.text("today")
        } catch (e: ApiError) {
            error = e.message
        }
    }

    val setup = options
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text("New report", Modifier.weight(1f), fontWeight = FontWeight.Bold, color = Brand.ink)
            TextButton(onClick = if (recorded == null) close else saved) { Text(if (recorded == null) "Cancel" else "Close") }
        }
        if (setup == null) {
            ErrorText(error)
            if (error == null) CircularProgressIndicator()
            return@Column
        }
        Note("Once sent, a report is kept exactly as written with the date and time. It cannot be edited or deleted.")
        val categories = setup.list("categories")
        val priorities = setup.list("priorities")
        val locations = setup.optJSONArray("locations")?.strings().orEmpty()
        Field("Title", title, { title = it })
        Choice("Category", categories.map { it.text("label") }, category?.text("label") ?: "Choose") { category = categories[it] }
        Choice("Priority", priorities.map { it.text("label") }, priority?.text("label") ?: "Choose") { priority = priorities[it] }
        DateButton("Date of incident", date) { date = it }
        Choice("Location", locations, location.ifBlank { "Choose" }) { location = locations[it] }
        TextArea("What happened? Say what, when, how many and who you told.", description) { description = it }
        Text("Photos or documents (optional, up to 5)", fontWeight = FontWeight.SemiBold, color = Brand.ink)
        files.toList().forEachIndexed { index, file ->
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text("File ${index + 1}" + if (context.contentResolver.getType(file) == "application/pdf") " (PDF)" else " (photo)", Modifier.weight(1f))
                if (recorded == null) TextButton(onClick = { files.remove(file) }) { Text("Remove") }
            }
        }
        if (recorded == null && files.size < 5) OutlinedButton(onClick = { chooser.launch("*/*") }, Modifier.fillMaxWidth()) { Text("Choose photo or PDF") }
        Row(Modifier.fillMaxWidth().clickable { ownerOnly = !ownerOnly }, verticalAlignment = Alignment.CenterVertically) {
            Checkbox(ownerOnly, { ownerOnly = it })
            Text("Only the Owner can read this report (tick if it is about the Manager)", fontSize = 13.sp)
        }
        ErrorText(error)
        Button(
            enabled = !busy && (recorded != null || (title.isNotBlank() && category != null && priority != null && location.isNotBlank() && description.isNotBlank())),
            modifier = Modifier.fillMaxWidth(),
            onClick = {
                busy = true
                error = null
                scope.launch {
                    try {
                        // Sent once; a second tap after a failed upload only sends the files left.
                        if (recorded == null) {
                            val body = JSONObject().put("token", setup.text("token")).put("title", title.trim())
                                .put("category", category!!.text("key")).put("priority", priority!!.text("key"))
                                .put("incident_date", date).put("location", location).put("description", description.trim())
                                .put("owner_only", ownerOnly)
                            recorded = api.post("/escalations", body).getInt("id")
                        }
                        while (sent < files.size) {
                            val file = files[sent]
                            val pdf = context.contentResolver.getType(file) == "application/pdf"
                            val bytes = if (pdf) {
                                context.contentResolver.openInputStream(file)?.use { it.readBytes() } ?: throw ApiError("That file could not be read.")
                            } else {
                                val out = java.io.ByteArrayOutputStream()
                                shrinkBitmap(context, file, 2000).compress(android.graphics.Bitmap.CompressFormat.JPEG, 85, out)
                                out.toByteArray()
                            }
                            api.upload("/escalations/$recorded/files", "files[]", bytes, if (pdf) "attachment.pdf" else "photo.jpg", if (pdf) "application/pdf" else "image/jpeg")
                            sent++
                        }
                        saved()
                    } catch (e: ApiError) {
                        error = if (recorded == null) e.message else "The report was sent and is on record, but a file did not upload: ${e.message}"
                    }
                    busy = false
                }
            },
        ) { Text(if (busy) "Sending…" else if (recorded != null) "Try the upload again" else "Send report") }
    }
}

@Composable
private fun ReportDetail(api: Api, id: Int, back: () -> Unit) {
    BackHandler(onBack = back)
    var report by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var message by remember { mutableStateOf<String?>(null) }
    var reload by remember { mutableStateOf(0) }
    var busy by remember { mutableStateOf(false) }
    var status by remember { mutableStateOf("") }
    var note by remember { mutableStateOf("") }
    val scope = rememberCoroutineScope()

    LaunchedEffect(id, reload) {
        try {
            val json = api.getObject("/escalations/$id")
            report = json
            if (status.isBlank()) status = json.text("status")
        } catch (e: ApiError) {
            error = e.message
        }
    }

    fun send(path: String, body: JSONObject, after: () -> Unit = {}) {
        busy = true
        error = null
        scope.launch {
            try {
                message = api.post("/escalations/$id/$path", body).text("message")
                after()
                reload++
            } catch (e: ApiError) {
                error = e.message
            }
            busy = false
        }
    }

    val data = report
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text(data?.text("number") ?: "Report", Modifier.weight(1f), fontWeight = FontWeight.ExtraBold, fontSize = 18.sp, color = Brand.ink)
            TextButton(onClick = back) { Text("Back") }
        }
        if (data == null) {
            ErrorText(error)
            if (error == null) CircularProgressIndicator()
            return@Column
        }
        Text(data.text("title"), fontWeight = FontWeight.Bold, fontSize = 17.sp, color = Brand.ink)
        Panel {
            Column(Modifier.padding(12.dp)) {
                Figure("Priority", data.text("priority"))
                Figure("Status", data.text("status_label"))
                Figure("Category", data.text("category"))
                Figure("Date of incident", data.text("incident"))
                Figure("Location", data.text("location"))
                Figure("Sent by", data.text("sent_by"))
                Figure("Sent at", data.text("sent_at"))
                Figure("Assigned to", data.text("assigned_to").ifBlank { "Nobody yet" })
                if (data.optBoolean("owner_only")) Figure("Who can read it", "Only the Owner")
            }
        }
        Text(data.text("description"), color = Brand.ink)
        data.optJSONArray("files")?.strings()?.takeIf { it.isNotEmpty() }?.let {
            Text("Attachments: " + it.joinToString(", ") + " (open them on the website)", fontSize = 12.sp, color = Brand.muted)
        }

        Text("History", fontWeight = FontWeight.Bold, color = Brand.ink, modifier = Modifier.padding(top = 8.dp))
        Text("Every step is saved with the person and the time. Nothing here can be changed.", fontSize = 12.sp, color = Brand.muted)
        data.list("history").forEach { event ->
            Panel {
                Column(Modifier.padding(10.dp)) {
                    Text("${event.text("who")} · ${event.text("at")}", fontSize = 12.sp, color = Brand.muted)
                    if (event.text("detail").isNotEmpty()) Text(event.text("detail"), fontWeight = FontWeight.SemiBold, color = Brand.ink)
                    if (event.text("body").isNotEmpty()) Text(event.text("body"), color = Brand.ink)
                }
            }
        }

        message?.let { Text(it, color = Brand.good) }
        ErrorText(error)
        if (data.optBoolean("can_review")) {
            val statuses = data.list("statuses")
            Text("Respond", fontWeight = FontWeight.Bold, color = Brand.ink, modifier = Modifier.padding(top = 8.dp))
            Choice("Status", statuses.map { it.text("label") }, statuses.firstOrNull { it.text("key") == status }?.text("label") ?: "Choose") { status = statuses[it].text("key") }
            TextArea("Manager comment / action taken (needed to mark it Resolved)", note) { note = it }
            Button(enabled = !busy, modifier = Modifier.fillMaxWidth(), onClick = { send("status", JSONObject().put("status", status).put("body", note)) { note = "" } }) { Text("Save") }
            val people = data.list("people")
            if (people.isNotEmpty()) {
                Choice("Assign to", people.map { it.text("name") }, data.text("assigned_to").ifBlank { "Choose" }) { send("assign", JSONObject().put("assigned_to", people[it].getInt("id"))) }
            }
        } else {
            Text("Add a comment", fontWeight = FontWeight.Bold, color = Brand.ink, modifier = Modifier.padding(top = 8.dp))
            TextArea("Comment", note) { note = it }
            Button(enabled = !busy && note.isNotBlank(), modifier = Modifier.fillMaxWidth(), onClick = { send("comment", JSONObject().put("body", note)) { note = "" } }) { Text("Add comment") }
        }
    }
}
