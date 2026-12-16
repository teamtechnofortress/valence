package com.technofortress.valence

import android.app.DatePickerDialog
import androidx.compose.foundation.clickable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.layout.size
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Search
import androidx.compose.material3.Icon
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.material3.Surface
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.shadow
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.delay
import org.json.JSONObject
import java.util.Calendar

/** The website's colours: the red of its dashboard banner and side menu on a light grey page. */
object Brand {
    val red = Color(0xFFC8102E)
    val deep = Color(0xFF8F0B1F)
    val tint = Color(0xFFFDE7EA)
    val ink = Color(0xFF1D2433)
    val muted = Color(0xFF6B7385)
    val page = Color(0xFFF4F5F8)
    val line = Color(0xFFE3E6EE)
    val good = Color(0xFF18864B)
    val bad = Color(0xFFC62828)
}

@Composable
fun ValenceTheme(content: @Composable () -> Unit) {
    MaterialTheme(
        colorScheme = lightColorScheme(
            primary = Brand.red, onPrimary = Color.White, secondary = Brand.red, secondaryContainer = Brand.tint,
            primaryContainer = Brand.tint, onPrimaryContainer = Brand.deep,
            background = Brand.page, surface = Color.White, onSurface = Brand.ink, onSurfaceVariant = Brand.muted,
            surfaceContainer = Color.White, surfaceContainerHigh = Color.White, surfaceContainerHighest = Color(0xFFF0F1F4),
            outline = Color(0xFFCFD4E0), outlineVariant = Brand.line,
        ),
        content = content,
    )
}

/** A white rounded card like the website's, with a soft shadow. */
@Composable
fun Panel(modifier: Modifier = Modifier, onClick: (() -> Unit)? = null, plain: Boolean = false, content: @Composable () -> Unit) {
    val shape = RoundedCornerShape(12.dp)
    Surface(
        modifier = modifier.fillMaxWidth().let { if (plain) it else it.shadow(2.dp, shape, clip = false) }.let { if (onClick != null) it.clip(shape).clickable(onClick = onClick) else it },
        shape = shape, color = if (plain) Color.Transparent else Color.White,
    ) { content() }
}

@Composable
fun Waiting(problem: String?, retry: () -> Unit) {
    Box(Modifier.fillMaxSize().padding(24.dp), contentAlignment = Alignment.Center) {
        if (problem == null) {
            CircularProgressIndicator()
        } else {
            Column(horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.spacedBy(12.dp)) {
                Text(problem)
                Button(onClick = retry) { Text("Try again") }
            }
        }
    }
}

@Composable
fun Note(text: String) {
    Text(text, Modifier.padding(16.dp), color = MaterialTheme.colorScheme.onSurfaceVariant)
}

@Composable
fun ErrorText(text: String?) {
    if (!text.isNullOrBlank()) Text(text, Modifier.padding(vertical = 4.dp), color = MaterialTheme.colorScheme.error)
}

@Composable
fun Field(
    label: String,
    value: String,
    onChange: (String) -> Unit,
    modifier: Modifier = Modifier.fillMaxWidth(),
    number: Boolean = false,
    secret: Boolean = false,
    enabled: Boolean = true,
) {
    OutlinedTextField(
        value = value,
        onValueChange = onChange,
        label = { Text(label) },
        singleLine = true,
        enabled = enabled,
        modifier = modifier,
        visualTransformation = if (secret) PasswordVisualTransformation() else VisualTransformation.None,
        keyboardOptions = KeyboardOptions(
            keyboardType = when {
                secret -> KeyboardType.Password
                number -> KeyboardType.Decimal
                else -> KeyboardType.Text
            },
        ),
    )
}

/** A label with a value on the right. */
@Composable
fun Figure(label: String, value: String, strong: Boolean = false) {
    Row(Modifier.fillMaxWidth().padding(vertical = 2.dp)) {
        val weight = if (strong) FontWeight.Bold else FontWeight.Normal
        Text(label, Modifier.weight(1f), fontWeight = weight)
        Spacer(Modifier.width(8.dp))
        Text(value, fontWeight = weight)
    }
}

/** A tappable list row: optional picture, title and small print on the left, a figure on the right. */
@Composable
fun ListRow(title: String, detail: String, figure: String = "", note: String = "", picture: Boolean = false, image: String? = null, noteColor: Color = Brand.muted, onClick: (() -> Unit)? = null) {
    Panel(Modifier.padding(horizontal = 12.dp, vertical = 5.dp), onClick) {
        Row(Modifier.padding(12.dp), verticalAlignment = Alignment.CenterVertically) {
            if (picture) {
                ProductPicture(image, Modifier.size(52.dp))
                Spacer(Modifier.width(12.dp))
            }
            Column(Modifier.weight(1f)) {
                Text(title, fontWeight = FontWeight.SemiBold, color = Brand.ink)
                if (detail.isNotBlank()) Text(detail, style = MaterialTheme.typography.bodySmall, color = Brand.muted)
            }
            Spacer(Modifier.width(8.dp))
            Column(horizontalAlignment = Alignment.End) {
                if (figure.isNotBlank()) Text(figure, fontWeight = FontWeight.Bold, color = Brand.ink)
                if (note.isNotBlank()) Text(note, style = MaterialTheme.typography.bodySmall, color = noteColor)
            }
        }
    }
}

/** The search box used on the list screens. */
@Composable
fun SearchBox(label: String, value: String, onChange: (String) -> Unit) {
    OutlinedTextField(
        value = value, onValueChange = onChange, singleLine = true,
        placeholder = { Text(label) },
        leadingIcon = { Icon(Icons.Filled.Search, contentDescription = null) },
        shape = RoundedCornerShape(10.dp),
        colors = OutlinedTextFieldDefaults.colors(focusedContainerColor = Color.White, unfocusedContainerColor = Color.White, focusedBorderColor = Brand.red),
        modifier = Modifier.fillMaxWidth().padding(horizontal = 12.dp, vertical = 8.dp),
    )
}

/** A choice from a short list. */
@Composable
fun Choice(label: String, options: List<String>, selected: String, modifier: Modifier = Modifier.fillMaxWidth(), onSelect: (Int) -> Unit) {
    var open by remember { mutableStateOf(false) }
    Box(modifier) {
        OutlinedButton(onClick = { open = true }, modifier = Modifier.fillMaxWidth()) { Text("$label: $selected", maxLines = 1) }
        DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
            options.forEachIndexed { index, option ->
                DropdownMenuItem(text = { Text(option) }, onClick = { open = false; onSelect(index) })
            }
        }
    }
}

/** A dialog whose contents scroll, with one main action. */
@Composable
fun FormDialog(title: String, confirm: String, onDismiss: () -> Unit, busy: Boolean = false, onConfirm: () -> Unit, content: @Composable () -> Unit) {
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title) },
        text = {
            Column(Modifier.heightIn(max = 440.dp).verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(8.dp)) { content() }
        },
        confirmButton = { TextButton(onClick = onConfirm, enabled = !busy) { Text(confirm) } },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

@Composable
fun DateButton(label: String, value: String, onPick: (String) -> Unit) {
    val context = LocalContext.current
    OutlinedButton(
        modifier = Modifier.fillMaxWidth(),
        onClick = {
            val now = Calendar.getInstance()
            DatePickerDialog(
                context,
                { _, year, month, day -> onPick("%04d-%02d-%02d".format(java.util.Locale.US, year, month + 1, day)) },
                now.get(Calendar.YEAR), now.get(Calendar.MONTH), now.get(Calendar.DAY_OF_MONTH),
            ).show()
        },
    ) { Text(if (value.isBlank()) label else "$label: ${value.split("-").reversed().joinToString("/")}") }
}

/** A searchable list that loads page by page. */
@Composable
fun PagedList(
    api: Api,
    path: String,
    query: Map<String, String>,
    refresh: Int = 0,
    onPage: (JSONObject) -> Unit = {},
    header: @Composable () -> Unit = {},
    columns: Int = 1,
    row: @Composable (JSONObject) -> Unit,
) {
    var rows by remember { mutableStateOf<List<JSONObject>>(emptyList()) }
    var page by remember { mutableStateOf(1) }
    var more by remember { mutableStateOf(false) }
    var loading by remember { mutableStateOf(true) }
    var error by remember { mutableStateOf<String?>(null) }
    var wanted by remember { mutableStateOf(1) }

    LaunchedEffect(path, query, refresh) {
        wanted = 1
        page = 0
    }
    LaunchedEffect(path, query, refresh, wanted) {
        if (wanted == 1) delay(250) // let typing finish
        loading = true
        error = null
        try {
            val json = api.getObject(path, query + ("page" to wanted.toString()))
            rows = if (wanted == 1) json.list("data") else rows + json.list("data")
            page = wanted
            val meta = json.optJSONObject("meta")
            more = meta != null && meta.optInt("current_page") < meta.optInt("last_page")
            onPage(json)
        } catch (e: ApiError) {
            error = e.message
        }
        loading = false
    }

    LazyVerticalGrid(
        columns = GridCells.Fixed(columns), modifier = Modifier.fillMaxSize(),
        contentPadding = PaddingValues(horizontal = if (columns > 1) 12.dp else 0.dp, vertical = 4.dp),
        horizontalArrangement = Arrangement.spacedBy(10.dp), verticalArrangement = Arrangement.spacedBy(if (columns > 1) 10.dp else 0.dp),
    ) {
        item(span = { GridItemSpan(maxLineSpan) }) { header() }
        items(rows) { row(it) }
        item(span = { GridItemSpan(maxLineSpan) }) {
            Column(Modifier.fillMaxWidth().padding(12.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                ErrorText(error)
                when {
                    loading -> CircularProgressIndicator()
                    more -> OutlinedButton(onClick = { wanted = page + 1 }) { Text("Show more") }
                    rows.isEmpty() && error == null -> Note("Nothing to show.")
                }
            }
        }
    }
}
