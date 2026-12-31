package com.technofortress.valence

import android.content.Intent
import android.net.Uri
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.BackHandler
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.offset
import androidx.compose.ui.draw.shadow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.AddShoppingCart
import androidx.compose.material.icons.filled.AccountCircle
import androidx.compose.material.icons.filled.BarChart
import androidx.compose.material.icons.filled.BrokenImage
import androidx.compose.material.icons.filled.Category
import androidx.compose.material.icons.filled.FactCheck
import androidx.compose.material.icons.filled.Flag
import androidx.compose.material.icons.filled.Group
import androidx.compose.material.icons.filled.History
import androidx.compose.material.icons.filled.ListAlt
import androidx.compose.material.icons.filled.LocalShipping
import androidx.compose.material.icons.filled.Pause
import androidx.compose.material.icons.filled.Payments
import androidx.compose.material.icons.filled.PointOfSale
import androidx.compose.material.icons.filled.Receipt
import androidx.compose.material.icons.filled.Replay
import androidx.compose.material.icons.filled.Schedule
import androidx.compose.material.icons.filled.Settings
import androidx.compose.material.icons.filled.ShoppingBag
import androidx.compose.material.icons.filled.Store
import androidx.compose.material.icons.filled.SwapHoriz
import androidx.compose.material.icons.filled.SwapVert
import androidx.compose.material.icons.filled.VpnKey
import androidx.compose.material.icons.filled.Widgets
import androidx.compose.material.icons.filled.Dashboard
import androidx.compose.material.icons.filled.Description
import androidx.compose.material.icons.filled.Inventory2
import androidx.compose.material.icons.filled.Language
import androidx.compose.material.icons.filled.Menu
import androidx.compose.material.icons.filled.People
import androidx.compose.material.icons.filled.Print
import androidx.compose.material.icons.filled.ReceiptLong
import androidx.compose.material3.Badge
import androidx.compose.material3.BadgedBox
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.DrawerValue
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.ModalDrawerSheet
import androidx.compose.material3.ModalNavigationDrawer
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationBarItemDefaults
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.rememberDrawerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.key
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.launch
import org.json.JSONObject

class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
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

enum class Tab(val title: String, val icon: ImageVector, val section: String, vararg val needs: String) {
    Dashboard("Dashboard", Icons.Filled.Dashboard, "", "dashboard.view"),
    Sell("New Sale", Icons.Filled.AddShoppingCart, "SALES", "sales.create", "sales.complete"),
    Saved("Saved Sales", Icons.Filled.Pause, "SALES", "sales.create", "sales.complete"),
    Sales("Sales History", Icons.Filled.ReceiptLong, "SALES", "sales.view"),
    Returns("Returns & Cancellations", Icons.Filled.Replay, "SALES", "returns.view"),
    Credits("Credit Sales & Debts", Icons.Filled.Payments, "SALES", "credits.view"),
    Invoices("Invoices", Icons.Filled.Description, "SALES", "invoices.view"),
    Register("Cash Register", Icons.Filled.PointOfSale, "SALES", "registers.view"),
    Products("Products", Icons.Filled.Inventory2, "INVENTORY", "products.view"),
    Categories("Categories", Icons.Filled.Category, "INVENTORY", "categories.view"),
    StockCount("Stock Count", Icons.Filled.FactCheck, "INVENTORY", "stock_adjustments.create"),
    Adjustments("Stock Adjustments", Icons.Filled.SwapHoriz, "INVENTORY", "stock_adjustments.view"),
    Damaged("Damaged Stock", Icons.Filled.BrokenImage, "INVENTORY", "stock_adjustments.view"),
    Batches("Batches & Expiry", Icons.Filled.Schedule, "INVENTORY", "products.view"),
    Crates("Empty Crates", Icons.Filled.Widgets, "INVENTORY", "crates.view"),
    Deliveries("Deliveries", Icons.Filled.LocalShipping, "INVENTORY", "deliveries.view"),
    Purchases("Purchases", Icons.Filled.ShoppingBag, "PURCHASES", "purchases.view"),
    PurchaseOrders("Purchase Orders", Icons.Filled.ListAlt, "PURCHASES", "purchase_orders.view"),
    Prices("Price Overview", Icons.Filled.SwapVert, "PURCHASES", "purchases.view"),
    Suppliers("Suppliers", Icons.Filled.Store, "PURCHASES", "suppliers.view"),
    Customers("Salesmen", Icons.Filled.People, "MANAGEMENT / REPORTS", "customers.view"),
    Expenses("Expenses", Icons.Filled.Receipt, "MANAGEMENT / REPORTS", "expenses.view"),
    Reports("Reports", Icons.Filled.BarChart, "MANAGEMENT / REPORTS", "reports.view"),
    Escalations("Reports & Escalations", Icons.Filled.Flag, "ADMINISTRATION", "escalations.create"),
    Team("Team", Icons.Filled.Group, "ADMINISTRATION", "team.view"),
    Roles("Roles", Icons.Filled.VpnKey, "ADMINISTRATION", "roles.view"),
    Logs("Activity Logs", Icons.Filled.History, "ADMINISTRATION", "logs.view"),
    MyAccount("My Account", Icons.Filled.AccountCircle, "ACCOUNT"),
    Settings("Settings", Icons.Filled.Settings, "ACCOUNT", "settings.view"),
    Printer("Printer", Icons.Filled.Print, "ACCOUNT"),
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
    val tabs = Tab.entries.filter { it.needs.isEmpty() || session.can(*it.needs) }
    val first = tabs.firstOrNull()
    var tab by remember { mutableStateOf(first) }
    var userMenu by remember { mutableStateOf(false) }
    // The cart lives here, so looking at another screen does not lose it.
    val till = remember { TillState() }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    val drawer = rememberDrawerState(DrawerValue.Closed)

    BackHandler(drawer.isOpen || tab != first) {
        if (drawer.isOpen) scope.launch { drawer.close() } else tab = first
    }

    fun leave() {
        scope.launch {
            runCatching { api.post("/logout") }
            api.token = null
            signOut()
        }
    }

    fun pick(item: Tab) {
        val page = webPages[item]
        if (page == null) {
            tab = item
        } else {
            runCatching { context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(session.webUrl.trimEnd('/') + page))) }
        }
    }

    @Composable
    fun Menu(onPick: (Tab) -> Unit) = SideMenu(session, tabs, tab, till.cart.size, onPick, ::leave) {
        runCatching { context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(session.webUrl))) }
    }

    @Composable
    fun Page(wide: Boolean) {
        Scaffold(
            containerColor = Brand.page,
            topBar = {
                Surface(shadowElevation = 2.dp, color = Color.White) {
                    Row(Modifier.statusBarsPadding().fillMaxWidth().height(56.dp).padding(horizontal = 4.dp), verticalAlignment = Alignment.CenterVertically) {
                        if (!wide) {
                            IconButton(onClick = { scope.launch { drawer.open() } }) { Icon(Icons.Filled.Menu, contentDescription = "Menu", tint = Brand.ink) }
                        } else {
                            Spacer(Modifier.width(16.dp))
                        }
                        Text(tab?.title ?: "", Modifier.weight(1f), fontSize = 20.sp, fontWeight = FontWeight.Bold, color = Brand.ink, maxLines = 1)
                        Text(session.business, color = Brand.muted, fontSize = 13.sp, maxLines = 1, modifier = Modifier.widthIn(max = 150.dp))
                        Box {
                            IconButton(onClick = { userMenu = true }) {
                                Box(Modifier.size(34.dp).clip(CircleShape).background(Brand.red), contentAlignment = Alignment.Center) {
                                    Text(session.name.take(1).uppercase(), color = Color.White, fontWeight = FontWeight.Bold)
                                }
                            }
                            DropdownMenu(expanded = userMenu, onDismissRequest = { userMenu = false }) {
                                DropdownMenuItem(text = { Column { Text(session.name, fontWeight = FontWeight.Bold); Text(session.role, fontSize = 12.sp, color = Brand.muted) } }, onClick = {}, enabled = false)
                                DropdownMenuItem(text = { Text("Sign out") }, onClick = { userMenu = false; leave() })
                            }
                        }
                    }
                }
            },
            bottomBar = {
                if (!wide) {
                    // Sell sits in the middle as a raised round button, as on the reference app.
                    val navPad = WindowInsets.navigationBars.asPaddingValues().calculateBottomPadding()
                    val order = listOf(Tab.Dashboard, Tab.Sales, Tab.Sell, Tab.Products, Tab.Customers).filter { it in tabs }
                    Box(Modifier.fillMaxWidth().height(84.dp + navPad)) {
                        Surface(Modifier.align(Alignment.BottomCenter).fillMaxWidth().height(64.dp + navPad), shadowElevation = 12.dp, color = Color.White) {}
                        Row(Modifier.align(Alignment.BottomCenter).fillMaxWidth().padding(bottom = navPad).height(64.dp), verticalAlignment = Alignment.CenterVertically) {
                            order.forEach {
                                val on = it == tab
                                if (it == Tab.Sell) {
                                    Box(Modifier.weight(1f).fillMaxHeight(), contentAlignment = Alignment.TopCenter) {
                                        Box(
                                            Modifier.offset(y = (-20).dp).size(62.dp).shadow(8.dp, CircleShape).clip(CircleShape)
                                                .background(Brush.linearGradient(listOf(Brand.red, Color(0xFFEF4B5F)))).clickable { tab = it },
                                            contentAlignment = Alignment.Center,
                                        ) {
                                            BadgedBox(badge = { if (till.cart.isNotEmpty()) Badge(containerColor = Color.White, contentColor = Brand.red) { Text("${till.cart.size}") } }) {
                                                Icon(it.icon, contentDescription = "New sale", tint = Color.White, modifier = Modifier.size(30.dp))
                                            }
                                        }
                                    }
                                } else {
                                    Column(Modifier.weight(1f).fillMaxHeight().clickable { tab = it }, horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.Center) {
                                        Icon(it.icon, contentDescription = null, tint = if (on) Brand.red else Brand.muted)
                                        Text(if (it == Tab.Sales) "Sales" else it.title, fontSize = 11.sp, fontWeight = if (on) FontWeight.Bold else FontWeight.Normal, color = if (on) Brand.red else Brand.muted, maxLines = 1)
                                    }
                                }
                            }
                        }
                    }
                }
            },
        ) { padding ->
            Box(Modifier.padding(padding)) {
                key(tab) {
                when (tab) {
                    Tab.Dashboard -> DashboardScreen(api, session, { tab = it })
                    Tab.Sell -> SellScreen(api, printer, session, till)
                    Tab.Products -> ProductsScreen(api, session)
                    Tab.Invoices -> InvoicesScreen(api, session)
                    Tab.Returns -> ReturnsScreen(api, session)
                    Tab.Escalations -> EscalationsScreen(api)
                    Tab.Expenses -> ExpensesScreen(api, session)
                    Tab.Sales -> SalesScreen(api, printer)
                    Tab.Customers -> CustomersScreen(api, session)
                    Tab.Reports -> ReportsScreen(api)
                    Tab.Printer -> PrinterScreen(printer)
                    null -> Note("Your role has no screens in the app. Use the website.")
                    else -> modules[tab]?.let { ModuleScreen(api, it, tab == Tab.Purchases && session.can("purchases.create")) }
                }
                }
            }
        }
    }

    // A tablet keeps the side menu open, like the website; a phone slides it in.
    BoxWithConstraints(Modifier.fillMaxSize()) {
        if (maxWidth >= 840.dp) {
            Row(Modifier.fillMaxSize()) {
                Box(Modifier.width(250.dp)) { Menu(::pick) }
                Box(Modifier.weight(1f)) { Page(true) }
            }
        } else {
            ModalNavigationDrawer(
                drawerState = drawer,
                drawerContent = {
                    ModalDrawerSheet(drawerContainerColor = Color.Transparent, modifier = Modifier.width(290.dp)) {
                        Menu { pick(it); scope.launch { drawer.close() } }
                    }
                },
            ) { Page(false) }
        }
    }
}

/** The website's red side menu: brand, sections, and who is signed in. */
@Composable
private fun SideMenu(session: Session, tabs: List<Tab>, current: Tab?, cartCount: Int, pick: (Tab) -> Unit, signOut: () -> Unit, openWebsite: () -> Unit) {
    Column(
        Modifier.fillMaxSize().background(Brush.verticalGradient(listOf(Brand.red, Brand.deep))).statusBarsPadding().navigationBarsPadding(),
    ) {
        Row(Modifier.padding(horizontal = 18.dp, vertical = 16.dp), verticalAlignment = Alignment.CenterVertically) {
            Image(painterResource(R.drawable.logo), contentDescription = null, Modifier.size(38.dp))
            Spacer(Modifier.width(10.dp))
            Column {
                Text("VALENCE", color = Color.White, fontWeight = FontWeight.ExtraBold, fontSize = 18.sp)
                Text("ENTERPRISES", color = Color.White.copy(alpha = 0.75f), fontSize = 11.sp, letterSpacing = 2.sp)
            }
        }
        HorizontalDivider(color = Color.White.copy(alpha = 0.2f))
        Column(Modifier.padding(horizontal = 18.dp, vertical = 10.dp)) {
            Text("STORE", color = Color.White.copy(alpha = 0.6f), fontSize = 11.sp, letterSpacing = 1.sp)
            Text(session.business, color = Color.White, fontWeight = FontWeight.Bold, maxLines = 1)
        }
        HorizontalDivider(color = Color.White.copy(alpha = 0.2f))
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(vertical = 6.dp)) {
            var lastSection = "-"
            tabs.forEach { item ->
                if (item.section != lastSection) {
                    lastSection = item.section
                    if (item.section.isNotEmpty()) {
                        Text(item.section, Modifier.padding(start = 18.dp, top = 14.dp, bottom = 4.dp), color = Color.White.copy(alpha = 0.6f), fontSize = 11.sp, letterSpacing = 1.sp)
                    }
                }
                val on = item == current
                Row(
                    Modifier.fillMaxWidth().background(if (on) Color.Black.copy(alpha = 0.24f) else Color.Transparent)
                        .clickable { pick(item) }.padding(horizontal = 18.dp, vertical = 13.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Icon(item.icon, contentDescription = null, tint = Color(0xFFFFD6DC), modifier = Modifier.size(22.dp))
                    Spacer(Modifier.width(14.dp))
                    Text(item.title + if (item == Tab.Sell && cartCount > 0) " ($cartCount)" else "", color = Color.White, fontSize = 15.sp, fontWeight = if (on) FontWeight.Bold else FontWeight.Normal)
                }
            }
            Row(
                Modifier.fillMaxWidth().clickable(onClick = openWebsite).padding(horizontal = 18.dp, vertical = 13.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Icon(Icons.Filled.Language, contentDescription = null, tint = Color(0xFFFFD6DC), modifier = Modifier.size(22.dp))
                Spacer(Modifier.width(14.dp))
                Text("Open full website", color = Color.White, fontSize = 15.sp)
            }
        }
        HorizontalDivider(color = Color.White.copy(alpha = 0.2f))
        Row(Modifier.padding(horizontal = 18.dp, vertical = 12.dp), verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text(session.name, color = Color.White, fontWeight = FontWeight.Bold, maxLines = 1)
                Text(session.role, color = Color.White.copy(alpha = 0.75f), fontSize = 12.sp)
            }
            OutlinedButton(onClick = signOut, border = BorderStroke(1.dp, Color.White.copy(alpha = 0.6f)), colors = ButtonDefaults.outlinedButtonColors(contentColor = Color.White)) { Text("Sign out") }
        }
    }
}
