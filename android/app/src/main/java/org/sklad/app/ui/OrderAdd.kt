package org.sklad.app.ui

import org.sklad.app.ERP
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Remove
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilledTonalIconButton
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.TopAppBarDefaults
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import org.sklad.app.data.Product
import org.sklad.app.data.fmtQty
import org.sklad.app.repo

/**
 * Дозаказ: покупатель заказал ещё, пока заказ собирают. Товар — поиском или сканом, потом количество.
 * Строка сразу появляется в сборке, а в заказ 1С (сумма, резерв) её записывает обмен раз в минуту.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun OrderAddScreen(guid: String, nav: Nav) {
    val ctx = LocalContext.current
    val repo = ctx.repo
    val rev by repo.rev.collectAsState()
    val order by produceState(repo.db.order(guid), rev) { value = withContext(Dispatchers.IO) { repo.db.order(guid) } }
    var chosen by remember { mutableStateOf<Product?>(null) }

    OnScan { code ->
        val hit = withContext(Dispatchers.IO) { repo.db.byBarcode(code).firstOrNull() }
        if (hit != null) { Feedback.ok(ctx); chosen = hit.product } else Feedback.bad(ctx)
    }

    Scaffold(
        topBar = {
            TopAppBar(
                title = {
                    Column {
                        Text("Добавить позицию", fontWeight = FontWeight.Bold)
                        Text(order?.number ?: "", fontSize = 13.sp)
                    }
                },
                navigationIcon = { IconButton(onClick = { nav.back() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, "Назад") } },
                colors = TopAppBarDefaults.topAppBarColors(containerColor = Navy, titleContentColor = Color.White, navigationIconContentColor = Color.White),
            )
        },
    ) { pad ->
        val o = order
        if (o == null || o.status == "sent") {
            Text(
                if (o == null) "Заказа уже нет в сборке" else "Заказ уже передан в $ERP — дозаказ оформите новым заказом",
                modifier = Modifier.padding(pad).padding(24.dp),
            )
            return@Scaffold
        }
        Column(Modifier.padding(pad).fillMaxSize()) {
            Text(
                "Покупатель дозаказал: товар добавится в этот заказ и в $ERP (сумма, резерв). Отсканируйте товар или найдите его.",
                fontSize = 14.sp, color = Color.Gray, modifier = Modifier.padding(start = 16.dp, end = 16.dp, top = 10.dp),
            )
            ProductPicker(Modifier) { p -> chosen = p }
        }
    }

    chosen?.let { p ->
        val inOrder = order?.lines?.firstOrNull { it.guid == p.guid && it.char.isEmpty() }
        QtyDialog(p, inOrder?.qty, onDismiss = { chosen = null }) { q ->
            repo.addToOrder(guid, p.guid, q)
            chosen = null
            nav.back()
        }
    }
}

@Composable
private fun QtyDialog(p: Product, already: Double?, onDismiss: () -> Unit, onAdd: (Double) -> Unit) {
    var text by remember { mutableStateOf("1") }
    val qty = text.replace(',', '.').toDoubleOrNull() ?: 0.0
    val ok = qty > 0 && qty <= 10_000
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text("Сколько добавить?", fontSize = 18.sp) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                Text(p.name, fontSize = 15.sp, maxLines = 3)
                SkuText(p.sku, p.code)
                Text("Остаток: ${fmtQty(p.stock)} ${p.unit}", fontSize = 13.sp, color = if (p.stock > 0) Color.Gray else Bad)
                if (already != null) Text("Уже в заказе: ${fmtQty(already)} — количество прибавится", fontSize = 13.sp, color = Navy)
                Row(verticalAlignment = Alignment.CenterVertically, modifier = Modifier.padding(top = 6.dp)) {
                    FilledTonalIconButton(onClick = { if (qty > 1) text = fmtQty(qty - 1) }) { Icon(Icons.Filled.Remove, "Меньше") }
                    OutlinedTextField(
                        text, { v -> text = v.filter { it.isDigit() || it == '.' || it == ',' }.take(8) },
                        singleLine = true, label = { Text(p.unit.ifBlank { "Количество" }) },
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                        modifier = Modifier.width(120.dp).padding(horizontal = 8.dp),
                    )
                    FilledTonalIconButton(onClick = { text = fmtQty(qty + 1) }) { Icon(Icons.Filled.Add, "Больше") }
                }
            }
        },
        confirmButton = { Button(enabled = ok, onClick = { onAdd(qty) }) { Text("Добавить в заказ") } },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Отмена") } },
    )
}
