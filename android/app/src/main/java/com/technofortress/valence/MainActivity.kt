package com.technofortress.valence

import android.content.Intent
import android.net.Uri
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.BackHandler
import androidx.activity.compose.setContent
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Home
import androidx.compose.material.icons.filled.Inventory2
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material.icons.filled.People
import androidx.compose.material.icons.filled.PointOfSale
import androidx.compose.material.icons.filled.ReceiptLong
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalContext
import kotlinx.coroutines.launch
import org.json.JSONObject

class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val api = Api(applicationContext)
        val printer = Printer(applicationContext)
        setContent { ValenceTheme { App(api, printer) } }
    }
}

/** Who is signed in, and what their role lets them do. The server checks every action again. */
class Session(json: JSONObject) {
    val name: String = json.getJSONObject("user").text("name")
    val role: String = json.getJSONObject("user").text("role")
    val owner: Boolean = json.getJSONObject("user").optBoolean("owner")
    val business: String = json.getJSONObject("business").text("name")
    val webUrl: String = json.text("web_url")
    private val permissions = json.optJSONArray("permissions")?.strings()?.toSet().orEmpty()

    fun can(vararg any: String) = owner || any.any { it in permissions }
}

private enum class Tab(val title: String, val icon: ImageVector, vararg val needs: String) {
    Dashboard("Dashboard", Icons.Filled.Home, "dashboard.view"),
    Sell("Sell", Icons.Filled.PointOfSale, "sales.create", "sales.complete"),
    Products("Products", Icons.Filled.Inventory2, "products.view"),
    Sales("Sales", Icons.Filled.ReceiptLong, "sales.view"),
    Customers("Salesmen", Icons.Filled.People, "customers.view"),
}

@Composable
private fun App(api: Api, printer: Printer) {
    var session by remember { mutableStateOf<Session?>(null) }
    var signedIn by remember { mutableStateOf(api.token != null) }
    var problem by remember { mutableStateOf<String?>(null) }
    var attempt by remember { mutableStateOf(0) }

    api.onSignedOut = {
        session = null
        signedIn = false
    }

    LaunchedEffect(signedIn, attempt) {
        if (signedIn && session == null) {
            problem = null
            try {
                session = Session(api.getObject("/me"))
            } catch (e: ApiError) {
                problem = e.message
            }
        }
    }

    val current = session
    when {
        !signedIn -> LoginScreen(api) { profile ->
            session = Session(profile)
            signedIn = true
        }
        current == null -> Waiting(problem) { attempt++ }
        else -> Shell(api, printer, current) {
            session = null
            signedIn = false
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun Shell(api: Api, printer: Printer, session: Session, signOut: () -> Unit) {
    val tabs = Tab.entries.filter { session.can(*it.needs) }
    var tab by remember { mutableStateOf(tabs.firstOrNull()) }
    var menu by remember { mutableStateOf(false) }
    var printerOpen by remember { mutableStateOf(false) }
    // The cart lives here, so looking at another screen does not lose it.
    val till = remember { TillState() }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current

    BackHandler(printerOpen || (tab != tabs.firstOrNull())) {
        if (printerOpen) printerOpen = false else tab = tabs.firstOrNull()
    }

    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text(if (printerOpen) "Printer" else session.business, maxLines = 1) },
                actions = {
                    IconButton(onClick = { menu = true }) { Icon(Icons.Filled.MoreVert, contentDescription = "More") }
                    DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                        DropdownMenuItem(text = { Text("${session.name} · ${session.role}") }, onClick = {}, enabled = false)
                        DropdownMenuItem(text = { Text("Printer") }, onClick = { menu = false; printerOpen = true })
                        // Roles, settings and reports are done on the website.
                        DropdownMenuItem(text = { Text("Open website") }, onClick = {
                            menu = false
                            runCatching { context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(session.webUrl))) }
                        })
                        DropdownMenuItem(text = { Text("Sign out") }, onClick = {
                            menu = false
                            scope.launch {
                                runCatching { api.post("/logout") }
                                api.token = null
                                signOut()
                            }
                        })
                    }
                },
            )
        },
        bottomBar = {
            NavigationBar {
                tabs.forEach {
                    NavigationBarItem(
                        selected = it == tab && !printerOpen,
                        onClick = { tab = it; printerOpen = false },
                        icon = { Icon(it.icon, contentDescription = null) },
                        label = { Text(it.title, maxLines = 1) },
                    )
                }
            }
        },
    ) { padding ->
        Box(Modifier.padding(padding)) {
            if (printerOpen) {
                PrinterScreen(printer)
            } else {
                when (tab) {
                    Tab.Dashboard -> DashboardScreen(api)
                    Tab.Sell -> SellScreen(api, printer, session, till)
                    Tab.Products -> ProductsScreen(api, session)
                    Tab.Sales -> SalesScreen(api, printer)
                    Tab.Customers -> CustomersScreen(api, session)
                    null -> Note("Your role has no screens in the app. Use the website.")
                }
            }
        }
    }
}
