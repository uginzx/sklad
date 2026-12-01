package org.sklad.app.ui

import org.sklad.app.ERP
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.launch
import org.sklad.app.data.Repo
import org.sklad.app.repo

/**
 * «Фото с телефона» в карточке товара: свои неотправленные и снятые на телефонах снимки (с сервера, нужна сеть).
 * Долгое нажатие — удалить; уже лежащий в 1С файл помечается там на удаление.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun ProductShots(guid: String, onMessage: (String) -> Unit) {
    val ctx = LocalContext.current
    val repo = ctx.repo
    val rev by repo.rev.collectAsState()
    val scope = rememberCoroutineScope()
    var reload by remember { mutableIntStateOf(0) }
    val shots by produceState(emptyList<Repo.ProductShot>(), guid, rev, reload) { value = repo.productShots(guid) }
    var ask by remember { mutableStateOf<Repo.ProductShot?>(null) }
    if (shots.isEmpty()) return

    Column(Modifier.padding(top = 12.dp)) {
        Text("Фото с телефона (удалить — долгое нажатие)", fontSize = 13.sp, color = Color.Gray)
        LazyRow(horizontalArrangement = Arrangement.spacedBy(6.dp), modifier = Modifier.padding(top = 4.dp)) {
            items(shots, key = { it.key }) { s ->
                val bmp by produceState<android.graphics.Bitmap?>(null, s.key) { value = repo.productShotBitmap(guid, s) }
                Box(
                    Modifier.size(92.dp).background(Color(0xFFEDEFF2)).combinedClickable(onClick = {}, onLongClick = { ask = s }),
                    contentAlignment = Alignment.Center,
                ) {
                    bmp?.let { Image(it.asImageBitmap(), null, Modifier.size(92.dp), contentScale = ContentScale.Crop) }
                    if (s.id == null) Text("не отправлено", fontSize = 10.sp, color = Color.White,
                        modifier = Modifier.align(Alignment.BottomCenter).background(Warn).padding(horizontal = 4.dp))
                    else if (s.in1c) Text("в $ERP", fontSize = 10.sp, color = Color.White,
                        modifier = Modifier.align(Alignment.BottomCenter).background(Navy).padding(horizontal = 4.dp))
                }
            }
        }
    }

    ask?.let { s ->
        AlertDialog(
            onDismissRequest = { ask = null },
            title = { Text("Удалить фото?") },
            text = {
                Text(
                    when {
                        s.id == null -> "Снимок ещё не отправлен — он просто не уйдёт."
                        s.in1c -> "Фото уже в $ERP: файл в $ERP пометится на удаление (снять пометку можно в $ERP)."
                        else -> "Фото удалится с сервера и не уйдёт в $ERP."
                    },
                )
            },
            confirmButton = {
                Button(colors = ButtonDefaults.buttonColors(containerColor = Bad), onClick = {
                    ask = null
                    scope.launch {
                        runCatching { repo.deleteProductShot(guid, s) }
                            .onSuccess { r ->
                                onMessage(if (r == "manual") "Фото удалено. В $ERP его удалите вручную: оно ушло туда до версии с удалением." else "Фото удалено")
                                reload++
                            }
                            .onFailure { onMessage("Не удалось удалить: ${it.message ?: "нет связи"}") }
                    }
                }) { Text("Удалить") }
            },
            dismissButton = { TextButton(onClick = { ask = null }) { Text("Отмена") } },
        )
    }
}
