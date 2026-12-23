package com.technofortress.valence

import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch
import org.json.JSONObject

/** One product: what it is, and for those allowed, changing it. Only changed fields are sent. */
@Composable
fun ProductDetail(api: Api, session: Session, options: JSONObject, id: Int, close: () -> Unit, saved: () -> Unit) {
    var product by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    var editing by remember { mutableStateOf(false) }
    val changes = remember { mutableStateMapOf<String, String>() }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    val chooser = rememberLauncherForActivityResult(ActivityResultContracts.GetContent()) { chosen ->
        if (chosen != null) {
            busy = true
            error = null
            scope.launch {
                try {
                    api.upload("/products/$id/image", "image", shrinkPicture(context, chosen), "product.jpg", "image/jpeg")
                    product = api.getObject("/products/$id").getJSONObject("data")
                } catch (e: ApiError) {
                    error = e.message
                }
                busy = false
            }
        }
    }

    LaunchedEffect(id) {
        try {
            product = api.getObject("/products/$id").getJSONObject("data")
        } catch (e: ApiError) {
            error = e.message
        }
    }

    val item = product
    val canEdit = session.can("products.edit")

    fun save() {
        busy = true
        error = null
        scope.launch {
            try {
                val body = JSONObject()
                val variants = JSONObject()
                changes.forEach { (key, value) ->
                    // A variant field is keyed "variantId.field".
                    if ('.' in key) {
                        val (variant, field) = key.split('.', limit = 2)
                        val row = variants.optJSONObject(variant) ?: JSONObject().also { variants.put(variant, it) }
                        row.put(field, value)
                    } else {
                        body.put(key, value)
                    }
                }
                if (variants.length() > 0) body.put("variants", variants)
                api.put("/products/$id", body)
                saved()
            } catch (e: ApiError) {
                error = e.message
            }
            busy = false
        }
    }

    FormDialog(
        item?.text("name") ?: "Product",
        if (editing) "Save" else if (canEdit && item != null) "Edit" else "Close",
        close, busy,
        onConfirm = {
            when {
                editing -> if (changes.isEmpty()) close() else save()
                canEdit && item != null -> editing = true
                else -> close()
            }
        },
    ) {
        ErrorText(error)
        if (item == null) {
            if (error == null) CircularProgressIndicator()
            return@FormDialog
        }

        fun value(key: String, original: String) = changes[key] ?: original
        fun change(key: String, original: String, typed: String) {
            if (typed == original) changes.remove(key) else changes[key] = typed
        }

        @Composable
        fun input(label: String, key: String, original: String, number: Boolean = true, enabled: Boolean = true) {
            Field(label, value(key, original), { change(key, original, it) }, number = number, enabled = enabled)
        }

        val variants = item.list("variants")
        val hasVariants = item.optBoolean("has_variants")
        val stockOpen = item.optBoolean("can_set_stock")

        if (!editing) {
            Box { ProductPicture(item.text("image").ifBlank { null }, Modifier.fillMaxWidth().height(150.dp)) }
            Figure("Selling price", item.text("price"), true)
            Figure("Cost", item.text("cost"))
            Figure("In stock", item.text("stock"))
            Figure("Unit", item.text("unit"))
            if (item.text("sku").isNotBlank()) Figure("SKU", item.text("sku"))
            if (item.text("barcode").isNotBlank()) Figure("Barcode", item.text("barcode"))
            if (item.text("category").isNotBlank()) Figure("Category", item.text("category"))
            if (item.text("expiry_date").isNotBlank()) Figure("Expires", item.text("expiry_date").split("-").reversed().joinToString("/"))
            variants.forEach {
                Figure(it.text("label"), "₦${it.text("price_input")} · stock ${it.text("stock_input")}")
            }
            if (item.text("description").isNotBlank()) Text(item.text("description"))
            return@FormDialog
        }

        TextButton(onClick = { chooser.launch("image/*") }, enabled = !busy) { Text("Change picture") }
        input("Name", "name", item.text("name"), number = false)
        input("Barcode", "barcode", item.text("barcode"), number = false)

        val categories = options.list("categories")
        if (categories.isNotEmpty()) {
            val current = item.text("category_id")
            val chosen = value("category_id", current)
            Choice("Category", categories.map { it.text("name") }, categories.firstOrNull { it.getInt("id").toString() == chosen }?.text("name") ?: "None") {
                change("category_id", current, categories[it].getInt("id").toString())
            }
        }

        if (hasVariants) {
            variants.forEach {
                val key = it.getInt("id").toString()
                Text(it.text("label"), fontWeight = FontWeight.Bold)
                input("Cost (₦)", "$key.cost", it.text("cost_input"))
                input("Selling price (₦)", "$key.selling_price", it.text("price_input"))
                input("Quantity in stock", "$key.stock", it.text("stock_input"), enabled = stockOpen)
            }
        } else {
            input("Cost (₦)", "cost", item.text("cost_input"))
            input("Selling price (₦)", "selling_price", item.text("price_input"))
            input("Quantity in stock", "stock", item.text("stock_input"), enabled = stockOpen)
        }
        input("Low stock level", "min_stock_level", item.text("minimum_input"))

        val status = item.text("status")
        Choice("Status", listOf("Active", "Inactive"), value("status", status).replaceFirstChar { it.uppercase() }) {
            change("status", status, if (it == 0) "active" else "inactive")
        }
    }
}
