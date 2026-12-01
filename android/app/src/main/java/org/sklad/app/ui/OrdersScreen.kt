package org.sklad.app.ui

import org.sklad.app.ERP
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.Assignment
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.GridView
import androidx.compose.material.icons.filled.Menu
import androidx.compose.material.icons.filled.MoveToInbox
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material.icons.filled.Search
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.TopAppBarDefaults
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.produceState
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.material3.SnackbarDuration
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.SnackbarResult
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.TextButton
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import org.sklad.app.data.Order
import org.sklad.app.repo

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun OrdersScreen(nav: Nav) {
    val ctx = LocalContext.current
    val repo = ctx.repo
    val rev by repo.rev.collectAsState()
    val me = repo.userId
    val all by produceState(emptyList<Order>(), rev) {
        value = withContext(Dispatchers.IO) {
            repo.db.orders().sortedWith(
                compareByDescending<Order> { it.urgent }
                    .thenBy { statusRank(it, me) }
                    .thenBy { it.date },
            )
        }
    }
    // Убранные из списка (на всех телефонах) — только в разделе «Удалённые».
    val visible = all.filter { it.hidden == null }
    val hiddenCount = all.size - visible.size
    var hideAsk by remember { mutableStateOf<Order?>(null) }
    // Заказы, от которых отказался этот кладовщик (только у него): внизу, под «Отказанные мной». Снова за ним — на месте.
    val refusedSet = remember(rev) { repo.refusedOrders() }
    val isRefused = { o: Order -> o.guid in refusedSet && o.picker?.id != me }
    val orders = visible.filterNot(isRefused)
    val refused = visible.filter(isRefused)
    var showRefused by remember { mutableStateOf(false) }

    val snack = remember { SnackbarHostState() }
    // Подсказка «Вернуть» после отказа. Сброс justRefused не должен отменять показ, поэтому слушаем поток, а не ключ.
    LaunchedEffect(Unit) {
        repo.justRefused.collect { g ->
            if (g == null) return@collect
            repo.justRefused.value = null
            val number = withContext(Dispatchers.IO) { repo.db.order(g)?.number } ?: "Заказ"
            if (snack.showSnackbar("$number скрыт из списка", actionLabel = "Вернуть", duration = SnackbarDuration.Long) == SnackbarResult.ActionPerformed) {
                repo.unhideRefused(g)
            }
        }
    }


    val drafts by produceState(emptyList<org.sklad.app.data.Draft>(), rev) {
        value = withContext(Dispatchers.IO) { repo.db.drafts() }
    }

    // Скан на главном экране — сразу «Где лежит» по этому товару.
    OnScan { code ->
        val hit = withContext(Dispatchers.IO) { repo.db.byBarcode(code).firstOrNull() }
        if (hit != null) { Feedback.ok(ctx); nav.go(Screen.Product(hit.product.guid)) } else Feedback.bad(ctx)
    }

    Scaffold(
        snackbarHost = { SnackbarHost(snack) },
        topBar = {
            Column {
                TopAppBar(
                    title = { Text("Сборка заказов") },
                    actions = {
                        androidx.compose.material3.TextButton(
                            onClick = { nav.go(Screen.NewOrder) },
                            colors = androidx.compose.material3.ButtonDefaults.textButtonColors(contentColor = Color.White),
                        ) { Icon(Icons.Filled.Add, null); Text("Заказ", fontSize = 16.sp, modifier = Modifier.padding(start = 4.dp)) }
                        IconButton(onClick = { repo.kick() }) { Icon(Icons.Filled.Refresh, "Обновить") }
                    },
                    colors = TopAppBarDefaults.topAppBarColors(containerColor = Navy, titleContentColor = Color.White, actionIconContentColor = Color.White),
                )
                SyncLine()
                UpdateBanner()
            }
        },
        bottomBar = {
            val bRev by repo.board.rev.collectAsState()
            val newTasks by produceState(0, bRev) { value = withContext(Dispatchers.IO) { repo.board.newCount() } }
            // Своя панель: пять равных колонок на всю ширину — подписи не переносятся и не обрезаются.
            androidx.compose.material3.Surface(color = androidx.compose.material3.MaterialTheme.colorScheme.surfaceContainer, tonalElevation = 3.dp) {
                Row(Modifier.fillMaxWidth().navigationBarsPadding().height(68.dp)) {
                    NavCell("Задания", { nav.go(Screen.Tasks) }) {
                        androidx.compose.material3.BadgedBox(badge = { if (newTasks > 0) androidx.compose.material3.Badge { Text("$newTasks") } }) {
                            Icon(Icons.AutoMirrored.Filled.Assignment, null)
                        }
                    }
                    NavCell("Товары", { nav.go(Screen.Find) }) { Icon(Icons.Filled.Search, null) }
                    NavCell("Положить", { nav.go(Screen.Place) }) { Icon(Icons.Filled.MoveToInbox, null) }
                    NavCell("Ячейки", { nav.go(Screen.Cells) }) { Icon(Icons.Filled.GridView, null) }
                    NavCell("Ещё", { nav.go(Screen.Menu) }) { Icon(Icons.Filled.Menu, null) }
                }
            }
        },
    ) { pad ->
        if (orders.isEmpty() && drafts.isEmpty() && refused.isEmpty()) {
            Column(Modifier.padding(pad).fillMaxSize(), horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.Center) {
                Text("Заказов к сборке нет", fontSize = 18.sp, color = Color.Gray)
                Text("Новые появятся сами", fontSize = 14.sp, color = Color.Gray)
                if (hiddenCount > 0) TextButton(onClick = { nav.go(Screen.Hidden) }) { Text("Удалённые ($hiddenCount)") }
            }
        } else {
            LazyColumn(Modifier.padding(pad), contentPadding = androidx.compose.foundation.layout.PaddingValues(12.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                items(drafts, key = { "d" + it.uuid }) { d -> DraftCard(d, onRetry = { repo.dropDraft(d, retry = true) }, onDrop = { repo.dropDraft(d) }) }
                items(orders, key = { it.guid }) { o -> OrderCard(o, me, onLong = { hideAsk = o }) { nav.go(Screen.Pick(o.guid)) } }
                if (refused.isNotEmpty()) {
                    item(key = "refused") {
                        TextButton(onClick = { showRefused = !showRefused }, modifier = Modifier.fillMaxWidth()) {
                            Text((if (showRefused) "Свернуть отказанные" else "Отказанные мной") + " (${refused.size})", fontSize = 15.sp)
                        }
                    }
                    if (showRefused) items(refused, key = { "r" + it.guid }) { o ->
                        Column {
                            OrderCard(o, me) { nav.go(Screen.Pick(o.guid)) }
                            TextButton(onClick = { repo.unhideRefused(o.guid) }) { Text("Вернуть в список") }
                        }
                    }
                }
                if (hiddenCount > 0) item(key = "hidden") {
                    TextButton(onClick = { nav.go(Screen.Hidden) }, modifier = Modifier.fillMaxWidth()) { Text("Удалённые ($hiddenCount)", fontSize = 15.sp) }
                }
            }
        }
    }

    hideAsk?.let { o -> HideDialog(o, onDismiss = { hideAsk = null }) { repo.hideForAll(o.guid); hideAsk = null } }
}

/** Подтверждение «Убрать из списка»: заказ пропадёт у всех, в 1С ничего не меняется. */
@Composable
internal fun HideDialog(o: Order, onDismiss: () -> Unit, onHide: () -> Unit) {
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text("Убрать ${o.number} из списка?", fontSize = 18.sp) },
        text = { Text("Заказ пропадёт из сборки на всех телефонах. В $ERP он не меняется. Вернуть можно в разделе «Удалённые».") },
        confirmButton = { Button(onClick = onHide) { Text("Убрать") } },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Отмена") } },
    )
}

/** Заказы, убранные из списка: кто и когда убрал, «Вернуть». */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun HiddenOrdersScreen(nav: Nav) {
    val ctx = LocalContext.current
    val repo = ctx.repo
    val rev by repo.rev.collectAsState()
    val me = repo.userId
    val hidden by produceState(emptyList<Order>(), rev) {
        value = withContext(Dispatchers.IO) { repo.db.orders().filter { it.hidden != null }.sortedByDescending { it.hidden!!.at } }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text("Удалённые заказы") },
                navigationIcon = { IconButton(onClick = { nav.back() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, "Назад") } },
                colors = TopAppBarDefaults.topAppBarColors(containerColor = Navy, titleContentColor = Color.White, navigationIconContentColor = Color.White),
            )
        },
    ) { pad ->
        if (hidden.isEmpty()) {
            Text("Удалённых заказов нет", color = Color.Gray, modifier = Modifier.padding(pad).padding(24.dp))
            return@Scaffold
        }
        LazyColumn(Modifier.padding(pad), contentPadding = androidx.compose.foundation.layout.PaddingValues(12.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            items(hidden, key = { it.guid }) { o ->
                Column {
                    OrderCard(o, me) { nav.go(Screen.Pick(o.guid)) }
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text("Убрал ${o.hidden!!.by.ifBlank { "—" }} · ${fmtIso(o.hidden.at)}", fontSize = 13.sp, color = Color.Gray, modifier = Modifier.weight(1f).padding(start = 4.dp))
                        TextButton(onClick = { repo.unhideForAll(o.guid) }) { Text("Вернуть") }
                    }
                }
            }
        }
    }
}

/** «27.11 09:30» из ISO-даты с часовым поясом (как её отдаёт сервер и пишет телефон). */
private fun fmtIso(s: String): String = runCatching {
    val d = java.time.OffsetDateTime.parse(s).atZoneSameInstant(java.time.ZoneId.systemDefault())
    "%02d.%02d %02d:%02d".format(d.dayOfMonth, d.monthValue, d.hour, d.minute)
}.getOrDefault(s)

/** Пункт нижней панели: иконка и подпись в одну строку. */
@Composable
private fun androidx.compose.foundation.layout.RowScope.NavCell(label: String, onClick: () -> Unit, icon: @Composable () -> Unit) {
    Column(
        Modifier.weight(1f).fillMaxHeight().clickable(onClick = onClick),
        horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.Center,
    ) {
        icon()
        Text(label, fontSize = 12.sp, maxLines = 1, softWrap = false, modifier = Modifier.padding(top = 4.dp))
    }
}

private fun statusRank(o: Order, me: Int) = when {
    o.status == "picking" && o.picker?.id == me -> 0
    o.status == "new" -> 1
    o.status == "picking" -> 2
    o.status == "done" -> 3
    else -> 4
}

@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun OrderCard(o: Order, me: Int, onLong: (() -> Unit)? = null, onClick: () -> Unit) {
    val dim = o.status == "done" || o.status == "sent"
    Card(
        Modifier.fillMaxWidth().combinedClickable(onClick = onClick, onLongClick = onLong),
        colors = CardDefaults.cardColors(containerColor = if (dim) Color(0xFFF0F2F5) else Color.White),
    ) {
        Column(Modifier.padding(14.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(o.number, fontSize = 20.sp, fontWeight = FontWeight.Bold, modifier = Modifier.weight(1f))
                if (o.urgent) Chip("Срочно", Bad, Modifier.padding(end = 6.dp))
                StatusChip(o, me)
            }
            Text(o.customer, fontSize = 15.sp, color = Color.DarkGray, modifier = Modifier.padding(top = 2.dp))
            Row(Modifier.padding(top = 6.dp), verticalAlignment = Alignment.CenterVertically) {
                Text("${fmtDate(o.date)} · позиций ${o.lines.size}", fontSize = 14.sp, color = Color.Gray, modifier = Modifier.weight(1f))
                Text("${o.linesDone} из ${o.lines.size}", fontSize = 14.sp, fontWeight = FontWeight.Medium)
            }
            if (o.linesDone > 0) LinearProgressIndicator(
                progress = { o.linesDone.toFloat() / o.lines.size.coerceAtLeast(1) },
                modifier = Modifier.fillMaxWidth().padding(top = 6.dp),
            )
            if (o.comment.isNotBlank()) Text(o.comment, fontSize = 14.sp, color = Warn, modifier = Modifier.padding(top = 6.dp))
            o.shipment?.let { s -> Text("Отправлено: ${s.tracking.ifBlank { s.service }}", fontSize = 14.sp, color = Ok, modifier = Modifier.padding(top = 4.dp)) }
        }
    }
}

/** Заказ, созданный в приложении, пока его нет в сборке. */
@Composable
private fun DraftCard(d: org.sklad.app.data.Draft, onRetry: () -> Unit, onDrop: () -> Unit) {
    Card(Modifier.fillMaxWidth(), colors = CardDefaults.cardColors(containerColor = if (d.status == "error") Bad.copy(alpha = 0.08f) else Color(0xFFE3F0FF))) {
        Column(Modifier.padding(14.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(if (d.number.isNotBlank()) d.number else "Новый заказ", fontSize = 20.sp, fontWeight = FontWeight.Bold, modifier = Modifier.weight(1f))
                when (d.status) {
                    "pending" -> Chip("Отправляется", Warn)
                    "new" -> Chip("Создаётся в $ERP", Navy)
                    "created" -> Chip("Создан", Ok)
                    else -> Chip("Ошибка $ERP", Bad)
                }
            }
            Text(d.customer, fontSize = 15.sp, color = Color.DarkGray, modifier = Modifier.padding(top = 2.dp))
            Text(
                "${fmtDate(d.createdAt)} · позиций ${d.lines} · ${org.sklad.app.data.fmtQty(d.sum)} ₽" + if (d.author.isNotBlank()) " · ${d.author}" else "",
                fontSize = 14.sp, color = Color.Gray, modifier = Modifier.padding(top = 6.dp),
            )
            when (d.status) {
                "pending" -> Text("Уйдёт на сервер, как только появится связь", fontSize = 13.sp, color = Color.Gray)
                "new" -> Text(if (ERP == "1С") "1С забирает новые заказы раз в минуту" else "$ERP создаёт заказ за несколько секунд", fontSize = 13.sp, color = Color.Gray)
                "created" -> Text("Сейчас появится в списке на сборку", fontSize = 13.sp, color = Color.Gray)
                else -> Text(d.error, fontSize = 14.sp, color = Bad, modifier = Modifier.padding(top = 4.dp))
            }
            if (d.status != "created") Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                if (d.status == "error") androidx.compose.material3.TextButton(onClick = onRetry) { Text("Повторить") }
                androidx.compose.material3.TextButton(onClick = onDrop) { Text(if (d.status == "error") "Убрать" else "Отменить") }
            }
        }
    }
}

@Composable
fun StatusChip(o: Order, me: Int) = when (o.status) {
    "new" -> Chip("Новый", Navy)
    "picking" -> Chip(if (o.picker?.id == me) "Собираю я" else "Собирает ${o.picker?.name ?: ""}", if (o.picker?.id == me) Ok else Warn)
    "done" -> Chip("Собран", Ok)
    else -> Chip("Передан в $ERP", Color.Gray)
}
