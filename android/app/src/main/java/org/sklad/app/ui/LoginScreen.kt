package org.sklad.app.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.OutlinedButton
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
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.launch
import org.sklad.app.repo

@Composable
fun LoginScreen() {
    val ctx = LocalContext.current
    val repo = ctx.repo
    val scope = rememberCoroutineScope()
    var users by remember { mutableStateOf(repo.cachedUsers()) }
    var name by remember { mutableStateOf<String?>(null) }
    var pin by remember { mutableStateOf("") }
    var error by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }

    LaunchedEffect(Unit) {
        runCatching { users = repo.loadUsers() }.onFailure { if (users.isEmpty()) error = "Нет связи с сервером склада" }
    }

    LaunchedEffect(Unit) { org.sklad.app.Updater.check() }
    Column(Modifier.fillMaxSize().statusBarsPadding()) { UpdateBanner()
    Column(Modifier.fillMaxSize().padding(24.dp), horizontalAlignment = Alignment.CenterHorizontally) {
        Text(if (org.sklad.app.BuildConfig.INSTANCE == "lsf") "Склад · lsFusion" else "Склад", fontSize = 26.sp, fontWeight = FontWeight.Bold, color = Navy, modifier = Modifier.padding(top = 24.dp, bottom = 24.dp))
        val n = name
        if (n == null) {
            Text("Кто работает?", fontSize = 18.sp, modifier = Modifier.padding(bottom = 12.dp))
            LazyColumn(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                items(users) { u ->
                    Card(Modifier.fillMaxWidth().clickable { name = u; pin = ""; error = null }) {
                        Text(u, fontSize = 20.sp, modifier = Modifier.padding(18.dp))
                    }
                }
            }
            if (users.isEmpty() && error == null) CircularProgressIndicator()
        } else {
            Text(n, fontSize = 22.sp, fontWeight = FontWeight.Medium)
            Text("●".repeat(pin.length).ifEmpty { "Введите PIN" }, fontSize = 28.sp, modifier = Modifier.padding(vertical = 16.dp))
            val rows = listOf(listOf("1", "2", "3"), listOf("4", "5", "6"), listOf("7", "8", "9"), listOf("⌫", "0", "OK"))
            rows.forEach { row ->
                Row(horizontalArrangement = Arrangement.spacedBy(12.dp), modifier = Modifier.padding(vertical = 6.dp)) {
                    row.forEach { k ->
                        val action = {
                            when (k) {
                                "⌫" -> pin = pin.dropLast(1)
                                "OK" -> if (pin.length >= 4 && !busy) {
                                    busy = true
                                    scope.launch {
                                        runCatching { repo.login(n, pin) }.onFailure { error = it.message; pin = "" }
                                        busy = false
                                    }
                                }
                                else -> if (pin.length < 8) pin += k
                            }
                        }
                        if (k == "OK") Button(onClick = action, modifier = Modifier.height(64.dp).padding(0.dp)) { Text(k, fontSize = 22.sp) }
                        else OutlinedButton(onClick = action, modifier = Modifier.height(64.dp)) { Text(k, fontSize = 24.sp) }
                    }
                }
            }
            if (busy) CircularProgressIndicator(Modifier.padding(12.dp))
            TextButton(onClick = { name = null }) { Text("Другой сотрудник") }
        }
        error?.let { Text(it, color = Bad, modifier = Modifier.padding(top = 12.dp)) }
    }
}
}
