package com.technofortress.valence

import android.content.Context
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import org.json.JSONArray
import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLEncoder

class ApiError(message: String, val status: Int = 0) : Exception(message)

/** The only way the app reads or changes anything: the website's own server. */
class Api(context: Context) {
    private val prefs = context.getSharedPreferences("session", Context.MODE_PRIVATE)

    var token: String?
        get() = prefs.getString("token", null)
        set(value) {
            prefs.edit().apply { if (value == null) remove("token") else putString("token", value) }.apply()
        }

    /** Called when the server no longer accepts this phone. */
    var onSignedOut: () -> Unit = {}

    suspend fun get(path: String, query: Map<String, String> = emptyMap()): String {
        val tail = query.filterValues { it.isNotBlank() }
            .map { (key, value) -> "$key=" + URLEncoder.encode(value, "UTF-8") }.joinToString("&")
        return request("GET", if (tail.isEmpty()) path else "$path?$tail", null).decodeToString()
    }

    /** A file the server makes, such as a receipt PDF. */
    suspend fun download(path: String) = request("GET", path, null)

    suspend fun getObject(path: String, query: Map<String, String> = emptyMap()) = JSONObject(get(path, query))

    suspend fun getArray(path: String, query: Map<String, String> = emptyMap()) = JSONArray(get(path, query))

    suspend fun post(path: String, body: JSONObject = JSONObject()) = JSONObject(request("POST", path, body).decodeToString())

    /** Sends one picture as a form upload, the way a browser would. */
    suspend fun upload(path: String, field: String, bytes: ByteArray, filename: String, mime: String): JSONObject = withContext(Dispatchers.IO) {
        val boundary = "valence" + System.currentTimeMillis()
        val connection = URL("${BuildConfig.SERVER_URL}/api/v1$path").openConnection() as HttpURLConnection
        try {
            connection.requestMethod = "POST"
            connection.connectTimeout = 15_000
            connection.readTimeout = 60_000
            connection.doOutput = true
            connection.setRequestProperty("Accept", "application/json")
            connection.setRequestProperty("Content-Type", "multipart/form-data; boundary=$boundary")
            token?.let { connection.setRequestProperty("Authorization", "Bearer $it") }
            connection.outputStream.use {
                it.write("--$boundary\r\nContent-Disposition: form-data; name=\"$field\"; filename=\"$filename\"\r\nContent-Type: $mime\r\n\r\n".toByteArray())
                it.write(bytes)
                it.write("\r\n--$boundary--\r\n".toByteArray())
            }
            val status = connection.responseCode
            val received = (if (status < 400) connection.inputStream else connection.errorStream)?.use { it.readBytes() } ?: ByteArray(0)
            if (status >= 400) throw ApiError(explain(status, received.decodeToString()), status)
            JSONObject(received.decodeToString())
        } catch (e: IOException) {
            throw ApiError("Cannot reach the server. Check the internet connection.")
        } finally {
            connection.disconnect()
        }
    }

    suspend fun put(path: String, body: JSONObject) = JSONObject(request("PUT", path, body).decodeToString())

    suspend fun delete(path: String) = JSONObject(request("DELETE", path, null).decodeToString())

    private suspend fun request(method: String, path: String, body: JSONObject?): ByteArray = withContext(Dispatchers.IO) {
        val connection = URL("${BuildConfig.SERVER_URL}/api/v1$path").openConnection() as HttpURLConnection
        try {
            connection.requestMethod = method
            connection.connectTimeout = 15_000
            connection.readTimeout = 30_000
            connection.setRequestProperty("Accept", "application/json")
            token?.let { connection.setRequestProperty("Authorization", "Bearer $it") }
            if (body != null) {
                connection.doOutput = true
                connection.setRequestProperty("Content-Type", "application/json")
                connection.outputStream.use { it.write(body.toString().toByteArray()) }
            }
            val status = connection.responseCode
            val received = (if (status < 400) connection.inputStream else connection.errorStream)
                ?.use { it.readBytes() } ?: ByteArray(0)
            if (status < 400) return@withContext received

            if (status == 401 && token != null) {
                token = null
                withContext(Dispatchers.Main) { onSignedOut() }
            }
            throw ApiError(explain(status, received.decodeToString()), status)
        } catch (e: IOException) {
            throw ApiError("Cannot reach the server. Check the internet connection.")
        } finally {
            connection.disconnect()
        }
    }

    private fun explain(status: Int, text: String): String {
        val json = runCatching { JSONObject(text) }.getOrNull()
        val errors = json?.optJSONObject("errors")
        val first = errors?.keys()?.asSequence()?.firstOrNull()?.let { errors.getJSONArray(it).getString(0) }
        return first
            ?: json?.text("message")?.takeIf { it.isNotBlank() && status < 500 }
            ?: if (status == 404) "The server does not have this yet. Is the website up to date?"
            else "The server had a problem ($status). Check Sales before trying again."
    }
}

/** org.json turns a null into the word "null"; this gives an empty string instead. */
fun JSONObject.text(key: String): String = if (isNull(key)) "" else optString(key)

fun JSONArray.objects(): List<JSONObject> = (0 until length()).map { getJSONObject(it) }

fun JSONArray.strings(): List<String> = (0 until length()).map { getString(it) }

fun JSONObject.list(key: String): List<JSONObject> = optJSONArray(key)?.objects().orEmpty()
