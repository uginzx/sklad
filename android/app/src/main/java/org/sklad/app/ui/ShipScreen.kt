package org.sklad.app.ui

import org.sklad.app.ERP
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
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
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.launch
import org.json.JSONObject
import org.sklad.app.data.Repo
import org.sklad.app.data.fmtQty
import org.sklad.app.repo

/**
 * Отгрузка: вес и габариты коробки → сайт создаёт отправление своим плагином службы (СДЭК, Ozon, Яндекс Доставка),
 * возвращает трек; этикетка службы печатается на принтер этикеток. Нужна сеть.
 */
@OptIn(ExperimentalLayoutApi::class, ExperimentalFoundationApi::class)
@Composable
fun ShipScreen(guid: String, nav: Nav) {
    val ctx = LocalContext.current
    val repo = ctx.repo
    val scope = rememberCoroutineScope()
    val snack = remember { SnackbarHostState() }
    var info by remember { mutableStateOf<JSONObject?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var reload by remember { mutableStateOf(0) }
    // Места (коробки) отправления; размеры из списка коробок подставляются в выбранное место (cur).
    val places = remember { androidx.compose.runtime.mutableStateListOf(Repo.Place()) }
    var cur by remember { mutableStateOf(0) }
    var sizes by remember { mutableStateOf<List<Repo.LabelSize>>(emptyList()) }
    var label by remember { mutableStateOf<Repo.LabelSize?>(null) }
    var confirm by remember { mutableStateOf(false) }
    var busy by remember { mutableStateOf(false) }
    var addBox by remember { mutableStateOf(false) }
    var quote by remember { mutableStateOf<JSONObject?>(null) } // расчёт доставки службой по коробкам
    var quoting by remember { mutableStateOf(false) }
    var quoteError by remember { mutableStateOf<String?>(null) }
    var quoteAgain by remember { mutableStateOf(0) }
    var repriceAsk by remember { mutableStateOf(false) }
    var delBox by remember { mutableStateOf<Pair<Int, String>?>(null) }

    LaunchedEffect(reload) {
        error = null
        runCatching { repo.shipInfo(guid) }
            .onSuccess { i ->
                info = i
                val first = places[0]
                if (places.size == 1 && first.weight.isEmpty()) {
                    val hint = i.optDouble("weight_hint", 0.0)
                    if (hint > 0) places[0] = places[0].copy(weight = fmtQty(Math.round(hint * 100) / 100.0))
                }
                if (places.size == 1 && places[0].l.isEmpty()) repo.lastBox()?.let { (a, b, c) -> places[0] = places[0].copy(l = "$a", w = "$b", h = "$c") }
            }
            .onFailure { error = it.message ?: "Нужна сеть" }
        runCatching {
            sizes = repo.labelSizes()
            val last = repo.lastLabelSize("carrier")
            label = sizes.firstOrNull { last != null && it.w == last.first && it.h == last.second }
                ?: sizes.firstOrNull { it.w == 100 && it.h == 150 } ?: sizes.lastOrNull()
        }
    }

    // Цена доставки по коробкам — сразу, как только размеры и вес введены (через секунду после последней правки).
    val canShipNow = info?.optJSONObject("site")?.optBoolean("shippable") == true && info?.optJSONObject("shipment") == null
    val boxesKey = places.joinToString(";") { "${it.l}x${it.w}x${it.h}/${it.weight}" }
    LaunchedEffect(boxesKey, canShipNow, quoteAgain) {
        quote = null; quoteError = null
        if (!canShipNow || !places.all { it.ok }) return@LaunchedEffect
        kotlinx.coroutines.delay(900)
        quoting = true
        runCatching { repo.shipRate(guid, places.toList()) }
            .onSuccess { quote = it }
            .onFailure { if (it !is kotlinx.coroutines.CancellationException) quoteError = it.message ?: "нет связи" else throw it }
        quoting = false
    }

    Scaffold(topBar = { Bar("Отгрузка", nav) }, snackbarHost = { SnackbarHost(snack) }) { pad ->
        val i = info
        Column(Modifier.padding(pad).fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            if (i == null) {
                if (error != null) {
                    Text(error!!, color = Bad)
                    OutlinedButton(onClick = { reload++ }) { Text("Повторить") }
                } else CircularProgressIndicator()
                return@Column
            }
            val site = i.optJSONObject("site")
            val shipment = i.optJSONObject("shipment")

            // Куда и кому — из заказа сайта.
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    if (site != null) {
                        Text("Заказ сайта №${site.optInt("id")} · ${site.optString("state_name")}", fontSize = 13.sp, color = Color.Gray)
                        Text(site.optString("service"), fontSize = 17.sp, fontWeight = FontWeight.Bold)
                        if (site.optString("address").isNotBlank()) Text(site.optString("address"), fontSize = 15.sp)
                        Text(listOf(site.optString("customer"), site.optString("phone")).filter { it.isNotBlank() }.joinToString(" · "), fontSize = 15.sp)
                    }
                    i.optString("reason").takeIf { it.isNotBlank() && it != "null" }?.let { Text(it, color = Warn, fontSize = 15.sp) }
                }
            }

            if (shipment != null) {
                // Отправление уже есть: трек и повторная печать.
                Card(Modifier.fillMaxWidth()) {
                    Column(Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                        Text("Отправление создано", color = Ok, fontWeight = FontWeight.Bold, fontSize = 17.sp)
                        SelectionContainer { Text(shipment.optString("tracking").ifBlank { "трек появится позже" }, fontFamily = FontFamily.Monospace, fontSize = 22.sp) }
                        val nPlaces = shipment.optJSONArray("places")?.length() ?: 0
                        Text(
                            if (nPlaces > 1) "$nPlaces коробки, всего ${fmtQty(shipment.optDouble("weight"))} кг — этикетка на каждую"
                            else "Коробка ${fmtQty(shipment.optDouble("length"))}×${fmtQty(shipment.optDouble("width"))}×${fmtQty(shipment.optDouble("height"))} см, ${fmtQty(shipment.optDouble("weight"))} кг",
                            fontSize = 14.sp, color = Color.Gray,
                        )
                    }
                }
                LabelSizes(sizes, label, onPick = { label = it }, onSizes = { list, cur -> sizes = list; label = cur }, onError = { scope.launch { snack.showSnackbar(it) } })
                Button(enabled = label != null && !busy, onClick = {
                    busy = true
                    scope.launch {
                        runCatching { repo.printShipLabel(guid, label!!, 1) }
                            .onSuccess { snack.showSnackbar(if (it.online) "Этикетка службы отправлена на печать" else "В очереди: компьютер с принтером не на связи") }
                            .onFailure { snack.showSnackbar(it.message ?: "Ошибка") }
                        busy = false
                    }
                }, modifier = Modifier.fillMaxWidth().height(52.dp)) { Text("Напечатать этикетку службы ещё раз") }
                TextButton(onClick = { nav.home() }) { Text("К заказам") }
                return@Column
            }
            if (site == null || !site.optBoolean("shippable")) {
                TextButton(onClick = { nav.home() }) { Text("К заказам") }
                return@Column
            }

            // Коробки (места). Размер из списка ставится в выбранную коробку.
            val boxes = i.optJSONArray("boxes")
            if (cur >= places.size) cur = places.size - 1
            val sel = places[cur]
            Text(if (places.size > 1) "Размер для коробки ${cur + 1}, см" else "Коробка, см", fontWeight = FontWeight.Medium)
            FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                for (k in 0 until (boxes?.length() ?: 0)) {
                    val b = boxes!!.getJSONObject(k)
                    val bl = b.optInt("length"); val bw = b.optInt("width"); val bh = b.optInt("height")
                    val on = sel.l == "$bl" && sel.w == "$bw" && sel.h == "$bh"
                    SizeChip(text = "$bl×$bw×$bh", on = on, onLong = { delBox = b.optInt("id") to "$bl×$bw×$bh" }) {
                        places[cur] = places[cur].copy(l = "$bl", w = "$bw", h = "$bh")
                    }
                }
                SizeChip(text = "+ сохранить размер", on = false, onLong = {}) { addBox = true }
            }
            places.forEachIndexed { k, p ->
                Surface(
                    shape = RoundedCornerShape(10.dp),
                    border = BorderStroke(if (k == cur && places.size > 1) 2.dp else 1.dp, if (k == cur && places.size > 1) Navy else Color(0xFFD0D5DD)),
                    modifier = Modifier.fillMaxWidth().combinedClickable(onClick = { cur = k }, onLongClick = {}),
                ) {
                    Column(Modifier.padding(10.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                        if (places.size > 1) Row(verticalAlignment = Alignment.CenterVertically) {
                            Text("Коробка ${k + 1} из ${places.size}", fontWeight = FontWeight.Medium, modifier = Modifier.weight(1f))
                            TextButton(onClick = { places.removeAt(k); if (cur >= places.size) cur = places.size - 1 }) { Text("Убрать", color = Bad) }
                        }
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            NumField(p.l, { v -> places[k] = places[k].copy(l = v); cur = k }, "Длина", Modifier.weight(1f))
                            Text(" × ", fontSize = 18.sp)
                            NumField(p.w, { v -> places[k] = places[k].copy(w = v); cur = k }, "Ширина", Modifier.weight(1f))
                            Text(" × ", fontSize = 18.sp)
                            NumField(p.h, { v -> places[k] = places[k].copy(h = v); cur = k }, "Высота", Modifier.weight(1f))
                        }
                        NumField(p.weight, { v -> places[k] = places[k].copy(weight = v); cur = k }, "Вес коробки, кг", Modifier.fillMaxWidth(), decimal = true)
                    }
                }
            }
            if (places.size < 10) OutlinedButton(onClick = {
                places.add(Repo.Place(l = sel.l, w = sel.w, h = sel.h))
                cur = places.size - 1
            }) { Text("+ ещё коробка") }
            val hint = i.optDouble("weight_hint", 0.0)
            if (hint > 0) Text("По весам товаров из $ERP: ${fmtQty(Math.round(hint * 1000) / 1000.0)} кг без коробок — сверьте с весами" +
                if (places.size > 1) " (у вас всего ${fmtQty(Math.round(places.sumOf { it.kg } * 1000) / 1000.0)} кг)" else "", fontSize = 13.sp, color = Color.Gray)
            if (places.size > 1 && site.optString("plugin").contains("ozon")) Text("Ozon: на каждую коробку своё отправление со своим трек-номером и этикеткой", fontSize = 13.sp, color = Warn)

            // Доставка: сколько в заказе и сколько служба просит за эти коробки. Опт — новую цену можно поставить в заказ.
            ShippingPrice(
                wholesale = site.optBoolean("wholesale"), current = site.optDouble("shipping_cost", 0.0), paid = site.optBoolean("paid"),
                quote = quote, quoting = quoting, error = quoteError, canQuote = places.all { it.ok },
                onRetry = { quoteAgain++ }, onApply = { repriceAsk = true },
            )

            Text("Этикетка службы — на принтер этикеток", fontWeight = FontWeight.Medium)
            LabelSizes(sizes, label, onPick = { label = it }, onSizes = { list, cur -> sizes = list; label = cur }, onError = { scope.launch { snack.showSnackbar(it) } })

            val ok = places.all { it.ok }
            Button(
                enabled = ok && !busy, onClick = { confirm = true },
                modifier = Modifier.fillMaxWidth().height(56.dp),
                colors = ButtonDefaults.buttonColors(containerColor = Ok),
            ) { if (busy) CircularProgressIndicator(Modifier.size(22.dp), color = Color.White) else Text("Создать отправление", fontSize = 18.sp) }
        }
    }

    if (confirm) {
        val site = info?.optJSONObject("site")
        AlertDialog(
            onDismissRequest = { confirm = false },
            title = { Text("Создать отправление?") },
            text = {
                Text(
                    "${site?.optString("service")}\n" + places.mapIndexed { k, p -> (if (places.size > 1) "Коробка ${k + 1}: " else "Коробка ") + "${p.l}×${p.w}×${p.h} см, ${p.weight} кг" }.joinToString("\n") + "\n\n" +
                        "Заказ на сайте станет «Отправлен», служба получит заявку, покупателю придёт уведомление с треком.",
                )
            },
            confirmButton = {
                Button(onClick = {
                    confirm = false; busy = true
                    scope.launch {
                        runCatching { repo.ship(guid, places.toList(), label) }
                            .onSuccess { r ->
                                places[0].let { p -> repo.saveLastBox(p.l.toInt(), p.w.toInt(), p.h.toInt()) }
                                val track = r.optJSONObject("shipment")?.optString("tracking").orEmpty()
                                val labelErr = r.optString("label_error").takeIf { it.isNotBlank() && it != "null" }
                                snack.showSnackbar(
                                    when {
                                        labelErr != null -> "Отправление создано ($track), но этикетка не готова: $labelErr"
                                        r.optBoolean("printed") -> "Отправление создано: $track. Этикетка на печати"
                                        else -> "Отправление создано: $track"
                                    },
                                )
                                reload++
                            }
                            .onFailure { snack.showSnackbar(it.message ?: "Ошибка") }
                        busy = false
                    }
                }) { Text("Создать") }
            },
            dismissButton = { TextButton(onClick = { confirm = false }) { Text("Отмена") } },
        )
    }

    if (repriceAsk) quote?.let { q ->
        val amount = q.optDouble("rate", 0.0)
        AlertDialog(
            onDismissRequest = { repriceAsk = false },
            title = { Text("Обновить доставку в заказе?") },
            text = {
                Text("Доставка: ${rub(q.optDouble("current", 0.0))} → ${rub(amount)} ₽.\n\nСайт поменяет сумму заказа и отправит покупателю письмо с новой стоимостью; в $ERP поменяется строка «Доставка заказа».")
            },
            confirmButton = {
                Button(onClick = {
                    repriceAsk = false; busy = true
                    scope.launch {
                        runCatching { repo.shipReprice(guid, amount, places.toList()) }
                            .onSuccess { r ->
                                quote = null; busy = false
                                reload++ // сначала новая сумма на экране, потом сообщение (оно ждёт, пока его закроют)
                                snack.showSnackbar(
                                    if (!r.optBoolean("changed")) "Доставка уже такая — ничего не меняли"
                                    else "Доставка обновлена: ${rub(r.optDouble("old"))} → ${rub(r.optDouble("new"))} ₽" +
                                        if (r.optBoolean("emailed")) ", письмо покупателю отправлено" else ", письмо не ушло (нет почты?)",
                                )
                            }
                            .onFailure { snack.showSnackbar(it.message ?: "Ошибка") }
                        busy = false
                    }
                }) { Text("Обновить") }
            },
            dismissButton = { TextButton(onClick = { repriceAsk = false }) { Text("Отмена") } },
        )
    }

    if (addBox) {
        val p = places[cur.coerceIn(0, places.size - 1)]
        AlertDialog(
            onDismissRequest = { addBox = false },
            title = { Text("Сохранить размер коробки") },
            text = { Text("Сохранить ${p.l}×${p.w}×${p.h} см в список, чтобы выбирать одним нажатием?") },
            confirmButton = {
                Button(enabled = listOf(p.l, p.w, p.h).all { (it.toIntOrNull() ?: 0) > 0 }, onClick = {
                    addBox = false
                    scope.launch { runCatching { repo.addBox(p.l.toInt(), p.w.toInt(), p.h.toInt()) }.onSuccess { reload++ }.onFailure { snack.showSnackbar(it.message ?: "Ошибка") } }
                }) { Text("Сохранить") }
            },
            dismissButton = { TextButton(onClick = { addBox = false }) { Text("Отмена") } },
        )
    }

    delBox?.let { (id, name) ->
        AlertDialog(
            onDismissRequest = { delBox = null },
            title = { Text("Убрать коробку $name из списка?") },
            confirmButton = {
                Button(onClick = { delBox = null; scope.launch { runCatching { repo.deleteBox(id) }; reload++ } }) { Text("Убрать") }
            },
            dismissButton = { TextButton(onClick = { delBox = null }) { Text("Отмена") } },
        )
    }
}

private fun rub(v: Double): String = fmtQty(Math.round(v * 100) / 100.0)

/** Доставка в заказе и расчёт службы по введённым коробкам; опт — «Обновить доставку в заказе». */
@Composable
private fun ShippingPrice(
    wholesale: Boolean, current: Double, paid: Boolean, quote: JSONObject?, quoting: Boolean, error: String?, canQuote: Boolean,
    onRetry: () -> Unit, onApply: () -> Unit,
) {
    Surface(shape = RoundedCornerShape(10.dp), color = if (wholesale) Color(0xFFFFF7E6) else Color(0xFFF0F4F8), modifier = Modifier.fillMaxWidth()) {
        Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Text((if (wholesale) "Опт: доставка" else "Доставка") + " в заказе — ${rub(current)} ₽", fontWeight = FontWeight.Medium)
            when {
                !canQuote -> Text("Введите размеры и вес коробок — посчитаю, сколько возьмёт служба", fontSize = 13.sp, color = Color.Gray)
                quoting -> Row(verticalAlignment = Alignment.CenterVertically) {
                    CircularProgressIndicator(Modifier.size(18.dp), strokeWidth = 2.dp)
                    Text("  Считаю по коробкам…", fontSize = 14.sp, color = Color.Gray)
                }
                error != null -> Row(verticalAlignment = Alignment.CenterVertically) {
                    Text("Не посчиталось: $error", fontSize = 13.sp, color = Bad, modifier = Modifier.weight(1f))
                    TextButton(onClick = onRetry) { Text("Ещё раз") }
                }
            }
            quote?.let { q ->
                val rate = q.optDouble("rate", 0.0)
                val rows = q.optJSONArray("places")
                val diff = rate - current
                Text(
                    "Служба по коробкам: ${rub(rate)} ₽" + if (Math.abs(diff) >= 0.01) " (${if (diff > 0) "+" else "−"}${rub(Math.abs(diff))})" else "",
                    fontSize = 18.sp, fontWeight = FontWeight.Bold, color = if (diff > 0.01) Bad else Color.Unspecified,
                )
                if (rows != null && rows.length() > 1) for (k in 0 until rows.length()) {
                    Text("Коробка ${k + 1}: ${rub(rows.getJSONObject(k).optDouble("rate"))} ₽", fontSize = 13.sp, color = Color.Gray)
                }
                if (wholesale) when {
                    paid -> Text("Заказ уже оплачен — стоимость доставки меняйте вручную", fontSize = 13.sp, color = Warn)
                    Math.abs(diff) < 0.01 -> Text("Совпадает с заказом — менять не нужно", fontSize = 13.sp, color = Ok)
                    else -> Button(onClick = onApply) { Text("Обновить доставку в заказе: ${rub(rate)} ₽") }
                }
            }
        }
    }
}

@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun SizeChip(text: String, on: Boolean, onLong: () -> Unit, onClick: () -> Unit) {
    Surface(
        shape = RoundedCornerShape(8.dp),
        color = if (on) Navy else MaterialTheme.colorScheme.surface,
        border = BorderStroke(1.dp, if (on) Navy else Color(0xFFC3C9D2)),
        modifier = Modifier.combinedClickable(onClick = onClick, onLongClick = onLong),
    ) {
        Text(text, color = if (on) Color.White else Navy, fontSize = 15.sp, modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp))
    }
}

/**
 * Размер этикетки службы: выбрать, «+ свой» — добавить (список общий с окном печати), долгое нажатие — убрать.
 * onSizes — новый список с сервера и выбранный размер.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun LabelSizes(
    sizes: List<Repo.LabelSize>, current: Repo.LabelSize?, onPick: (Repo.LabelSize) -> Unit,
    onSizes: (List<Repo.LabelSize>, Repo.LabelSize?) -> Unit, onError: (String) -> Unit,
) {
    val repo = androidx.compose.ui.platform.LocalContext.current.repo
    val scope = rememberCoroutineScope()
    var adding by remember { mutableStateOf(false) }
    var removing by remember { mutableStateOf<Repo.LabelSize?>(null) }
    FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
        sizes.forEach { s -> SizeChip(text = "$s", on = s == current, onLong = { removing = s }) { onPick(s) } }
        SizeChip(text = "+ свой", on = false, onLong = {}) { adding = true }
    }
    if (adding) {
        var w by remember { mutableStateOf("") }
        var h by remember { mutableStateOf("") }
        AlertDialog(
            onDismissRequest = { adding = false },
            title = { Text("Свой размер этикетки") },
            text = {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text("В миллиметрах, как в настройках драйвера принтера: ширина — поперёк ленты.", fontSize = 13.sp, color = Color.Gray)
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        OutlinedTextField(w, { w = it.filter(Char::isDigit).take(3) }, label = { Text("Ширина") }, singleLine = true,
                            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number), modifier = Modifier.width(110.dp))
                        Text("×", fontSize = 20.sp, modifier = Modifier.padding(horizontal = 8.dp))
                        OutlinedTextField(h, { h = it.filter(Char::isDigit).take(3) }, label = { Text("Высота") }, singleLine = true,
                            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number), modifier = Modifier.width(110.dp))
                    }
                }
            },
            confirmButton = {
                Button(enabled = (w.toIntOrNull() ?: 0) >= 15 && (h.toIntOrNull() ?: 0) >= 15, onClick = {
                    val ww = w.toInt(); val hh = h.toInt()
                    scope.launch {
                        runCatching { repo.addLabelSize(ww, hh) }
                            .onSuccess { list -> onSizes(list, list.firstOrNull { it.w == ww && it.h == hh }) }
                            .onFailure { onError(it.message ?: "Нужна сеть") }
                        adding = false
                    }
                }) { Text("Добавить") }
            },
            dismissButton = { TextButton(onClick = { adding = false }) { Text("Отмена") } },
        )
    }
    removing?.let { s ->
        AlertDialog(
            onDismissRequest = { removing = null },
            title = { Text("Убрать размер $s из списка?") },
            confirmButton = {
                Button(onClick = {
                    scope.launch {
                        runCatching { repo.deleteLabelSize(s.id) }
                            .onSuccess { list -> onSizes(list, if (current == s) list.firstOrNull() else current) }
                            .onFailure { onError(it.message ?: "Нужна сеть") }
                        removing = null
                    }
                }) { Text("Убрать") }
            },
            dismissButton = { TextButton(onClick = { removing = null }) { Text("Отмена") } },
        )
    }
}

@Composable
private fun NumField(value: String, onChange: (String) -> Unit, label: String, modifier: Modifier, decimal: Boolean = false) {
    OutlinedTextField(
        value,
        { v -> onChange(if (decimal) v.filter { it.isDigit() || it == '.' || it == ',' }.take(7) else v.filter(Char::isDigit).take(3)) },
        label = { Text(label) }, singleLine = true, modifier = modifier,
        keyboardOptions = KeyboardOptions(keyboardType = if (decimal) KeyboardType.Decimal else KeyboardType.Number),
    )
}
