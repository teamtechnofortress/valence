package com.technofortress.valence

import org.json.JSONArray
import org.json.JSONObject
import java.text.DecimalFormat
import java.text.DecimalFormatSymbols
import java.util.Locale

/** Kobo as ₦1,234.50. Display only: the server does every sum that matters. */
fun naira(kobo: Long): String {
    val format = DecimalFormat("#,##0.00", DecimalFormatSymbols(Locale.US))
    return (if (kobo < 0) "-₦" else "₦") + format.format(Math.abs(kobo) / 100.0)
}

data class Variant(val id: Int, val label: String, val sku: String, val barcode: String, val price: Long, val stock: Double)

data class Tier(val id: Int, val unit: String, val per: Int, val price: Long)

data class Item(
    val type: String,
    val id: Int,
    val name: String,
    val sku: String,
    val barcode: String,
    val price: Long,
    val stock: Double,
    val unit: String,
    val variants: List<Variant>,
    val tiers: List<Tier>,
    val image: String? = null,
) {
    fun matches(search: String): Boolean {
        val wanted = search.trim().lowercase()
        return wanted.isEmpty() || (listOf(name, sku, barcode) + variants.flatMap { listOf(it.sku, it.barcode) })
            .any { it.lowercase().contains(wanted) }
    }
}

data class Line(val item: Item, val variant: Variant?, val tier: Tier?, val quantity: String, val price: String = "") {
    val key = "${item.type}:${item.id}:${variant?.id ?: ""}:${tier?.id ?: ""}"
    val name = item.name + (variant?.let { " (${it.label})" } ?: "")
    val detail = tier?.let { "${it.unit} of ${it.per}" } ?: "Single ${item.unit}".trim()
    val listPrice = tier?.price ?: variant?.price ?: item.price

    fun toJson(): JSONObject = JSONObject()
        .put("type", item.type)
        .put("id", item.id)
        .put("variant_id", variant?.id ?: JSONObject.NULL)
        .put("bulk_id", tier?.id ?: JSONObject.NULL)
        .put("qty", quantity)
        .put("price", price.ifBlank { null } ?: JSONObject.NULL)
}

fun List<Line>.toJson(): JSONArray = JSONArray().also { array -> forEach { array.put(it.toJson()) } }

/** Adds to the line already in the cart, or starts a new one. */
fun List<Line>.plus(item: Item, variant: Variant?, tier: Tier?, quantity: Double): List<Line> {
    val new = Line(item, variant, tier, plain(quantity))
    return if (any { it.key == new.key }) {
        map { if (it.key == new.key) it.copy(quantity = plain((it.quantity.toDoubleOrNull() ?: 0.0) + quantity)) else it }
    } else {
        this + new
    }
}

fun plain(number: Double): String =
    if (number == Math.floor(number)) number.toLong().toString() else "%.3f".format(Locale.US, number).trimEnd('0')

/** What a scanned or typed code points at: exact barcode or SKU, a variant's own code first. */
fun findByCode(items: List<Item>, code: String): List<Pair<Item, Variant?>> {
    val wanted = code.trim().lowercase()
    if (wanted.isEmpty()) return emptyList()
    fun same(value: String) = value.isNotEmpty() && value.lowercase() == wanted

    return items.flatMap { item ->
        val variants = item.variants.filter { same(it.barcode) || same(it.sku) }
        when {
            variants.isNotEmpty() -> variants.map { item to it }
            same(item.barcode) || same(item.sku) -> listOf(item to null)
            else -> emptyList()
        }
    }
}

fun parseItems(array: JSONArray?): List<Item> = array?.objects().orEmpty().map { json ->
    Item(
        type = json.text("type"),
        id = json.getInt("id"),
        name = json.text("name"),
        sku = json.text("sku"),
        barcode = json.text("barcode"),
        price = json.optLong("price"),
        stock = json.optDouble("stock", 0.0),
        unit = json.text("unit"),
        variants = json.list("variants").map {
            Variant(it.getInt("id"), it.text("label"), it.text("sku"), it.text("barcode"), it.optLong("price"), it.optDouble("stock", 0.0))
        },
        image = json.optString("image").takeIf { it.isNotBlank() && it != "null" },
        tiers = json.list("bulk").map { Tier(it.getInt("id"), it.text("unit"), it.getInt("per"), it.optLong("price")) },
    )
}
