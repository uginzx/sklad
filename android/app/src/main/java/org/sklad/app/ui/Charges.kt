package org.sklad.app.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import org.sklad.app.ERP
import org.sklad.app.data.Charge
import org.sklad.app.data.Order
import org.sklad.app.data.fmtQty

internal fun rubles(v: Double): String = fmtQty(Math.round(v * 100) / 100.0) + " ₽"

/** Доплаты, которых ещё нет в заказе учёта (или убираются оттуда). */
private fun Charge.waiting() = status == "pending" || status == "del_pending"

/** Строка под заказом: доставка и услуги из учёта, доплаты со склада. Нажатие — окно «Доставка и доплаты». */
@Composable
fun OrderMoneyLine(o: Order, onClick: () -> Unit) {
    if (o.services.isEmpty() && o.charges.isEmpty()) return
    val parts = o.services.map { "${it.name} ${rubles(it.sum)}" }
    val wait = o.charges.filter { it.status == "pending" }.sumOf { it.amount }
    val err = o.charges.count { it.status == "error" }
    Text(
        (parts + listOfNotNull(
            if (wait > 0) "доплата ${rubles(wait)} ждёт $ERP" else null,
            if (err > 0) "доплата не записана" else null,
        )).joinToString(" · "),
        fontSize = 14.sp, color = if (err > 0) Bad else Navy, maxLines = 2,
        modifier = Modifier.fillMaxWidth().clickable(onClick = onClick).padding(horizontal = 16.dp, vertical = 4.dp),
    )
}

private val REASONS = listOf("Упаковка", "Обрешётка", "Доставка до ТК", "Другое")

/** Доставка и услуги заказа из учёта, доплаты со склада: добавить («+ Сумма») и убрать. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun ChargesDialog(o: Order, onDismiss: () -> Unit, onAdd: (Double, String) -> Unit, onDrop: (Charge) -> Unit) {
    var adding by remember { mutableStateOf(false) }
    var drop by remember { mutableStateOf<Charge?>(null) }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text("Доставка и доплаты") },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                Text("В заказе $ERP", fontSize = 13.sp, color = Color.Gray)
                if (o.services.isEmpty()) Text("Доставки и услуг нет", fontSize = 15.sp)
                o.services.forEach { s ->
                    Row(Modifier.fillMaxWidth()) {
                        Text(s.name, fontSize = 15.sp, modifier = Modifier.weight(1f))
                        Text(rubles(s.sum), fontSize = 15.sp, fontWeight = FontWeight.Medium)
                    }
                }
                if (o.charges.isNotEmpty()) {
                    HorizontalDivider(Modifier.padding(vertical = 4.dp))
                    Text("Доплаты со склада", fontSize = 13.sp, color = Color.Gray)
                }
                o.charges.forEach { c ->
                    Row(verticalAlignment = Alignment.CenterVertically, modifier = Modifier.fillMaxWidth()) {
                        Column(Modifier.weight(1f)) {
                            Text("${c.reason} — ${rubles(c.amount)}", fontSize = 15.sp)
                            Text(
                                when (c.status) {
                                    "pending" -> "ждёт $ERP"
                                    "del_pending" -> "убирается из $ERP"
                                    "error" -> "$ERP не записала: ${c.error.ifBlank { "ошибка" }}"
                                    else -> if (c.error.isNotBlank()) "не убралась из $ERP: ${c.error}" else "в заказе $ERP"
                                } + if (c.user.isNotBlank()) " · ${c.user}" else "",
                                fontSize = 12.sp, color = if (c.status == "error" || c.error.isNotBlank()) Bad else if (c.waiting()) Warn else Color.Gray,
                            )
                        }
                        if (c.status != "del_pending") TextButton(onClick = { drop = c }) { Text("Убрать", color = Bad) }
                    }
                }
            }
        },
        confirmButton = { Button(onClick = { adding = true }) { Text("+ Сумма") } },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Закрыть") } },
    )

    if (adding) {
        var reason by remember { mutableStateOf(REASONS[0]) }
        var other by remember { mutableStateOf("") }
        var amount by remember { mutableStateOf("") }
        val sum = amount.replace(',', '.').toDoubleOrNull()?.takeIf { it > 0 && it <= 1_000_000 }
        val text = if (reason == "Другое") other.trim() else reason
        AlertDialog(
            onDismissRequest = { adding = false },
            title = { Text("Доплата к заказу ${o.number}") },
            text = {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                        REASONS.forEach { r -> FilterChip(reason == r, { reason = r }, label = { Text(r) }) }
                    }
                    if (reason == "Другое") OutlinedTextField(
                        other, { other = it.take(100) }, label = { Text("За что") }, singleLine = true, modifier = Modifier.fillMaxWidth(),
                    )
                    OutlinedTextField(
                        amount, { v -> amount = v.filter { it.isDigit() || it == ',' || it == '.' }.take(10) },
                        label = { Text("Сумма, ₽") }, singleLine = true, modifier = Modifier.fillMaxWidth(),
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                    )
                    Text("Строкой «Доплата» уйдёт в заказ $ERP. Сайт и покупатель не узнают.", fontSize = 12.sp, color = Color.Gray)
                }
            },
            confirmButton = {
                Button(enabled = sum != null && text.isNotEmpty(), onClick = { adding = false; onAdd(sum!!, text) }) {
                    Text(if (sum != null) "Добавить ${rubles(sum)}" else "Добавить")
                }
            },
            dismissButton = { TextButton(onClick = { adding = false }) { Text("Отмена") } },
        )
    }

    drop?.let { c ->
        AlertDialog(
            onDismissRequest = { drop = null },
            title = { Text("Убрать доплату?") },
            text = { Text("${c.reason} — ${rubles(c.amount)}" + if (c.status == "done") "\n\nСтрока уберётся и из заказа $ERP." else "") },
            confirmButton = { Button(onClick = { drop = null; onDrop(c) }) { Text("Убрать") } },
            dismissButton = { TextButton(onClick = { drop = null }) { Text("Отмена") } },
        )
    }
}
