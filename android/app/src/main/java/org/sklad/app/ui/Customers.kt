package org.sklad.app.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.PersonAdd
import androidx.compose.material.icons.filled.Search
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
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
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import org.sklad.app.data.Customer
import org.sklad.app.data.NewCustomer
import org.sklad.app.data.Party
import org.sklad.app.data.emailValid
import org.sklad.app.data.innValid
import org.sklad.app.repo

/** Строка под именем покупателя: вид, телефон, ИНН. */
internal fun customerLine(c: Customer): String =
    listOf(c.kindLabel, c.phone, if (c.inn.isNotBlank()) "ИНН ${c.inn}" else "").filter { it.isNotBlank() }.joinToString(" · ")

/**
 * Выбор покупателя: поиск по имени, телефону, ИНН, почте; без поиска — недавние сверху. «Новый покупатель» —
 * форма физлица, организации или ИП. new0 — уже набранный новый покупатель (вернулись к нему из заказа).
 */
@Composable
internal fun CustomerPicker(modifier: Modifier, new0: NewCustomer?, onPick: (Customer) -> Unit, onNew: (NewCustomer) -> Unit) {
    val repo = LocalContext.current.repo
    val rev by repo.rev.collectAsState()
    var text by remember { mutableStateOf("") }
    var creating by remember { mutableStateOf(new0 != null) }
    val found by produceState(emptyList<Customer>(), text, rev) {
        value = withContext(Dispatchers.IO) { repo.db.customers(text, 100) }
    }
    val recent by produceState(emptyList<Customer>(), text.isBlank(), rev) {
        value = if (text.isBlank()) withContext(Dispatchers.IO) { repo.db.recentCustomers() } else emptyList()
    }
    if (creating) {
        NewCustomerForm(modifier, new0 ?: NewCustomer(name = text.takeIf { t -> t.none { it.isDigit() } }.orEmpty().trim()),
            onPick = onPick, onBack = { creating = false }, onDone = onNew)
        return
    }
    Column(modifier.fillMaxSize()) {
        OutlinedTextField(text, { text = it }, singleLine = true, label = { Text("Имя, телефон, ИНН или почта") },
            modifier = Modifier.fillMaxWidth().padding(start = 12.dp, end = 12.dp, top = 12.dp))
        LazyColumn(contentPadding = PaddingValues(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            item {
                Card(Modifier.fillMaxWidth().clickable { creating = true }, colors = CardDefaults.cardColors(containerColor = Color(0xFFE3F0FF))) {
                    Row(Modifier.padding(14.dp), verticalAlignment = Alignment.CenterVertically) {
                        Icon(Icons.Filled.PersonAdd, null, tint = Navy); Gap(10.dp)
                        Text("Новый покупатель", fontSize = 17.sp, color = Navy, fontWeight = FontWeight.Medium)
                    }
                }
            }
            val shownRecent = if (text.isBlank()) recent else emptyList()
            if (shownRecent.isNotEmpty()) item { Text("Недавние", fontSize = 13.sp, color = Color.Gray, modifier = Modifier.padding(top = 6.dp)) }
            items(shownRecent, key = { "r" + it.guid }) { c -> CustomerRow(c) { onPick(c) } }
            if (shownRecent.isNotEmpty() && found.isNotEmpty()) item { Text("Все по алфавиту", fontSize = 13.sp, color = Color.Gray, modifier = Modifier.padding(top = 6.dp)) }
            items(found, key = { it.guid }) { c -> CustomerRow(c) { onPick(c) } }
            if (found.isEmpty()) item {
                Text(if (text.isBlank()) "Покупатели ещё не пришли из учёта — подождите синхронизации" else "Такого покупателя нет — заведите нового",
                    fontSize = 14.sp, color = Color.Gray, modifier = Modifier.padding(8.dp))
            }
            if (found.size >= 100) item { Text("Показаны первые 100 — уточните поиск", fontSize = 13.sp, color = Color.Gray, modifier = Modifier.padding(8.dp)) }
        }
    }
}

@Composable
private fun CustomerRow(c: Customer, onClick: () -> Unit) {
    Card(Modifier.fillMaxWidth().clickable(onClick = onClick), colors = CardDefaults.cardColors(containerColor = Color.White)) {
        Column(Modifier.padding(horizontal = 14.dp, vertical = 10.dp)) {
            Text(c.name, fontSize = 16.sp)
            val sub = customerLine(c)
            if (sub.isNotBlank()) Text(sub, fontSize = 13.sp, color = Color.Gray)
        }
    }
}

/**
 * Новый покупатель. Организация и ИП: ИНН или название → подсказка DaData заполняет наименование, КПП, ОГРН,
 * юридический адрес (без сети — вручную). Тот же телефон или ИНН в учёте — подсказка «Уже есть»; ИНН-дубль не пропускаем.
 */
@Composable
private fun NewCustomerForm(modifier: Modifier, initial: NewCustomer, onPick: (Customer) -> Unit, onBack: () -> Unit, onDone: (NewCustomer) -> Unit) {
    val repo = LocalContext.current.repo
    val scope = rememberCoroutineScope()
    var c by remember { mutableStateOf(initial) }
    var query by remember { mutableStateOf("") }
    var parties by remember { mutableStateOf<List<Party>>(emptyList()) }
    var searching by remember { mutableStateOf(false) }
    var searchError by remember { mutableStateOf("") }
    var status by remember { mutableStateOf("") }
    val org = c.kind != "person"

    fun search(q: String) {
        if (q.trim().length < 3) return
        searching = true; searchError = ""
        scope.launch {
            runCatching { repo.findParty(q) }
                .onSuccess { r -> parties = r.filter { c.kind == it.kind || q.trim().all(Char::isDigit) }; if (r.isEmpty()) searchError = "Ничего не нашлось — заполните вручную" }
                .onFailure { searchError = (it.message ?: "Нет сети") + " — заполните вручную" }
            searching = false
        }
    }
    fun choose(p: Party) {
        c = c.copy(kind = p.kind, name = p.name, fullName = p.fullName, inn = p.inn, kpp = p.kpp, ogrn = p.ogrn, legalAddress = p.address)
        status = when (p.status) { "", "ACTIVE" -> ""; "LIQUIDATED" -> "Организация ликвидирована"; "LIQUIDATING" -> "Организация ликвидируется"
            "BANKRUPT" -> "Банкротство"; "REORGANIZING" -> "Идёт реорганизация"; else -> p.status }
        parties = emptyList(); query = ""
    }

    val inn = c.inn.trim()
    val innNeed = if (c.kind == "company") 10 else 12
    val innError = when {
        inn.isEmpty() -> if (org) "Укажите ИНН" else ""
        inn.length != innNeed || !innValid(inn) -> "Неверный ИНН" + if (inn.length != innNeed) " — нужно $innNeed цифр" else ""
        else -> ""
    }
    val kppError = if (c.kind == "company" && c.kpp.isNotBlank() && !Regex("\\d{9}").matches(c.kpp.trim())) "КПП — 9 цифр" else ""
    val emailError = if (!emailValid(c.email)) "Неверная почта" else ""
    val dups by produceState(emptyList<Customer>(), c.phone, inn, c.kpp) {
        value = withContext(Dispatchers.IO) { repo.db.customerDups(c.phone, inn, if (c.kind == "company") c.kpp.trim() else "") }
    }
    val innDup = dups.firstOrNull { inn.isNotEmpty() && it.inn == inn }
    val ready = c.name.trim().length >= 2 && innError.isEmpty() && kppError.isEmpty() && emailError.isEmpty() && innDup == null

    Column(modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(12.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            listOf("person" to "Физлицо", "company" to "Организация", "ip" to "ИП").forEach { (k, label) ->
                FilterChip(selected = c.kind == k, onClick = { if (c.kind != k) { c = c.copy(kind = k); parties = emptyList(); status = "" } }, label = { Text(label) })
            }
        }
        if (org) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                OutlinedTextField(query, { query = it.take(100); if (it.trim().length == innNeed && it.trim().all(Char::isDigit)) search(it) },
                    singleLine = true, label = { Text("Найти по ИНН или названию") }, modifier = Modifier.weight(1f))
                if (searching) CircularProgressIndicator(Modifier.padding(start = 10.dp).padding(4.dp))
                else IconButton(onClick = { search(query) }) { Icon(Icons.Filled.Search, "Найти") }
            }
            if (searchError.isNotEmpty()) Text(searchError, fontSize = 13.sp, color = Warn)
            parties.forEach { p ->
                Card(Modifier.fillMaxWidth().clickable { choose(p) }, colors = CardDefaults.cardColors(containerColor = Color(0xFFE3F0FF))) {
                    Column(Modifier.padding(horizontal = 14.dp, vertical = 10.dp)) {
                        Text(p.name, fontSize = 16.sp, fontWeight = FontWeight.Medium)
                        Text(listOf("ИНН ${p.inn}", if (p.kpp.isNotBlank()) "КПП ${p.kpp}" else "").filter { it.isNotBlank() }.joinToString(" · "), fontSize = 13.sp, color = Color.Gray)
                        if (p.address.isNotBlank()) Text(p.address, fontSize = 13.sp, color = Color.Gray)
                        if (p.status.isNotBlank() && p.status != "ACTIVE") Text("Не действует: ${p.status}", fontSize = 13.sp, color = Bad)
                    }
                }
            }
        }
        OutlinedTextField(c.name, { c = c.copy(name = it.take(200)) }, singleLine = true,
            label = { Text(if (org) "Наименование" else "Имя или ФИО") }, modifier = Modifier.fillMaxWidth())
        if (org) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(c.inn, { c = c.copy(inn = it.filter(Char::isDigit).take(12)) }, singleLine = true, label = { Text("ИНН") },
                    isError = innError.isNotEmpty() && inn.isNotEmpty(), keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number), modifier = Modifier.weight(1f))
                if (c.kind == "company") OutlinedTextField(c.kpp, { c = c.copy(kpp = it.filter(Char::isDigit).take(9)) }, singleLine = true, label = { Text("КПП") },
                    isError = kppError.isNotEmpty(), keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number), modifier = Modifier.weight(1f))
            }
            listOf(innError.takeIf { inn.isNotEmpty() }, kppError).filter { !it.isNullOrEmpty() }.forEach { Text(it!!, fontSize = 13.sp, color = Bad) }
            if (status.isNotEmpty()) Text(status, fontSize = 13.sp, color = Bad)
            if (c.legalAddress.isNotBlank()) Text("Юридический адрес: ${c.legalAddress}", fontSize = 13.sp, color = Color.Gray)
        }
        OutlinedTextField(c.phone, { c = c.copy(phone = it.take(30)) }, singleLine = true, label = { Text("Телефон") },
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone), modifier = Modifier.fillMaxWidth())
        OutlinedTextField(c.email, { c = c.copy(email = it.take(100).trim()) }, singleLine = true, label = { Text("Почта") }, isError = emailError.isNotEmpty(),
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Email), modifier = Modifier.fillMaxWidth())
        AddressField(c.address, { c = c.copy(address = it) })
        if (org && c.legalAddress.isNotBlank() && c.address.isBlank()) {
            TextButton(onClick = { c = c.copy(address = c.legalAddress) }) { Text("Доставка — по юридическому адресу") }
        }
        dups.forEach { d ->
            val byInn = inn.isNotEmpty() && d.inn == inn
            Card(Modifier.fillMaxWidth(), colors = CardDefaults.cardColors(containerColor = if (byInn) Color(0xFFFDECEA) else Color(0xFFFFF4E0))) {
                Row(Modifier.padding(horizontal = 14.dp, vertical = 10.dp), verticalAlignment = Alignment.CenterVertically) {
                    Column(Modifier.weight(1f)) {
                        Text(if (byInn) "Этот ИНН уже есть в учёте" else "Такой телефон уже есть в учёте", fontSize = 13.sp, color = if (byInn) Bad else Warn)
                        Text(d.name, fontSize = 16.sp, fontWeight = FontWeight.Medium)
                        val sub = customerLine(d)
                        if (sub.isNotBlank()) Text(sub, fontSize = 13.sp, color = Color.Gray)
                    }
                    TextButton(onClick = { onPick(d) }) { Text("Выбрать") }
                }
            }
        }
        Text("Покупатель появится в учёте вместе с заказом", fontSize = 13.sp, color = Color.Gray)
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            OutlinedButton(onClick = onBack) { Text("К списку") }
            Button(enabled = ready, onClick = { onDone(c) }) { Text("Готово") }
        }
    }
}

/** Адрес доставки с подсказками DaData (без сети — просто поле). */
@Composable
internal fun AddressField(value: String, onChange: (String) -> Unit) {
    val repo = LocalContext.current.repo
    var typed by remember { mutableStateOf(false) }
    var hints by remember { mutableStateOf<List<String>>(emptyList()) }
    LaunchedEffect(value, typed) {
        if (!typed || value.trim().length < 3) { hints = emptyList(); return@LaunchedEffect }
        delay(500)
        hints = repo.findAddress(value).filter { it != value }.take(5)
    }
    Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
        OutlinedTextField(value, { onChange(it.take(500)); typed = true }, label = { Text("Адрес доставки") }, modifier = Modifier.fillMaxWidth(), minLines = 1, maxLines = 3)
        hints.forEach { h ->
            Text(h, fontSize = 14.sp, color = Navy, modifier = Modifier.fillMaxWidth().clickable { onChange(h); typed = false; hints = emptyList() }.padding(vertical = 6.dp, horizontal = 4.dp))
        }
    }
}

/** Правка покупателя из учёта: имя, телефон, почта, адрес доставки. ИНН и КПП здесь не меняются. */
@Composable
internal fun CustomerEditDialog(c: Customer, onDismiss: () -> Unit, onSave: (Customer) -> Unit) {
    val repo = LocalContext.current.repo
    var name by remember { mutableStateOf(c.name) }
    var phone by remember { mutableStateOf(c.phone) }
    var email by remember { mutableStateOf(c.email) }
    var address by remember { mutableStateOf(c.address) }
    val ok = name.trim().length >= 2 && emailValid(email)
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text("Покупатель") },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(name, { name = it.take(200) }, singleLine = true, label = { Text("Имя или наименование") }, modifier = Modifier.fillMaxWidth())
                OutlinedTextField(phone, { phone = it.take(30) }, singleLine = true, label = { Text("Телефон") },
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone), modifier = Modifier.fillMaxWidth())
                OutlinedTextField(email, { email = it.take(100).trim() }, singleLine = true, label = { Text("Почта") }, isError = !emailValid(email),
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Email), modifier = Modifier.fillMaxWidth())
                AddressField(address) { address = it }
                if (c.inn.isNotBlank()) Text(listOf("ИНН ${c.inn}", if (c.kpp.isNotBlank()) "КПП ${c.kpp}" else "").filter { it.isNotBlank() }.joinToString(" · "), fontSize = 13.sp, color = Color.Gray)
                Text("Изменения уйдут в учёт", fontSize = 13.sp, color = Color.Gray)
            }
        },
        confirmButton = { TextButton(enabled = ok, onClick = { onSave(repo.editCustomer(c, name, phone, email, address)) }) { Text("Сохранить") } },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Отмена") } },
    )
}
