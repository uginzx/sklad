package org.sklad.app.data

import android.content.ContentValues
import android.content.Context
import android.os.Build
import android.provider.MediaStore
import java.io.File

/**
 * Копия снимка в галерею телефона: «Изображения/Склад/<имя>_<N>.jpg», N — первый свободный номер
 * (как файлы в 1С: артикул_1, артикул_2…). Android 10+ (MediaStore, без разрешений); на старых — не сохраняем.
 * Ошибка сохранения не мешает основному делу — снимок всё равно уходит на сервер.
 */
object Gallery {
    private const val DIR = "Pictures/Склад/"

    fun save(ctx: Context, src: File, name: String) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q || !src.exists()) return
        runCatching {
            val base = name.trim().replace(Regex("""[\\/:*?"<>|\s]+"""), "_").trim('_').ifEmpty { "фото" }.take(80)
            val r = ctx.contentResolver
            val col = MediaStore.Images.Media.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY)
            // Занятые имена в нашей папке: base_1.jpg, base_2.jpg…
            val taken = HashSet<String>()
            r.query(
                col, arrayOf(MediaStore.Images.Media.DISPLAY_NAME),
                "${MediaStore.Images.Media.RELATIVE_PATH} = ? AND ${MediaStore.Images.Media.DISPLAY_NAME} LIKE ?",
                arrayOf(DIR, "${base}_%"), null,
            )?.use { c -> while (c.moveToNext()) taken += c.getString(0).lowercase() }
            var n = 1
            while ("${base}_$n.jpg".lowercase() in taken) n++
            val values = ContentValues().apply {
                put(MediaStore.Images.Media.DISPLAY_NAME, "${base}_$n.jpg")
                put(MediaStore.Images.Media.MIME_TYPE, "image/jpeg")
                put(MediaStore.Images.Media.RELATIVE_PATH, DIR)
                put(MediaStore.Images.Media.IS_PENDING, 1)
            }
            val uri = r.insert(col, values) ?: return
            try {
                r.openOutputStream(uri)?.use { out -> src.inputStream().use { it.copyTo(out) } }
                r.update(uri, ContentValues().apply { put(MediaStore.Images.Media.IS_PENDING, 0) }, null, null)
            } catch (e: Exception) {
                r.delete(uri, null, null)
                throw e
            }
        }
    }
}
