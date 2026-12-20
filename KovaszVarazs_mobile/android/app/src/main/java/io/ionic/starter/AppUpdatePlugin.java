package io.ionic.starter;

import android.content.Context;
import android.content.Intent;
import android.content.pm.ApplicationInfo;
import android.content.pm.PackageInfo;
import android.net.Uri;
import android.os.Build;
import android.provider.Settings;

import androidx.core.content.FileProvider;

import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.security.MessageDigest;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Önfrissítés: a telepített verzió adatai, a távoli APK adatai (Last-Modified, méret),
 * letöltés és a rendszer telepítőjének indítása.
 * Az ellenőrzés logikája (frissebb-e) a webes rétegben van: AppUpdateService.
 */
@CapacitorPlugin(name = "AppUpdate")
public class AppUpdatePlugin extends Plugin {

    private static final String UPDATE_DIR = "updates";

    private final ExecutorService executor = Executors.newSingleThreadExecutor();

    @PluginMethod
    public void getInstallInfo(PluginCall call) {
        try {
            Context ctx = getContext();
            PackageInfo info = ctx.getPackageManager().getPackageInfo(ctx.getPackageName(), 0);
            long versionCode = Build.VERSION.SDK_INT >= Build.VERSION_CODES.P
                ? info.getLongVersionCode()
                : info.versionCode;

            JSObject ret = new JSObject();
            ret.put("versionName", info.versionName);
            ret.put("versionCode", versionCode);
            ret.put("lastUpdateTime", info.lastUpdateTime);
            ret.put("isDebug", (ctx.getApplicationInfo().flags & ApplicationInfo.FLAG_DEBUGGABLE) != 0);
            call.resolve(ret);
        } catch (Exception e) {
            call.reject("Nem sikerült lekérdezni a telepített verziót", e);
        }
    }

    /** A távoli fájl módosítási ideje (ms, 0 ha ismeretlen) és mérete, 1 bájtos Range kéréssel. */
    @PluginMethod
    public void getRemoteInfo(PluginCall call) {
        String url = call.getString("url");
        if (url == null || url.isEmpty()) {
            call.reject("Hiányzó cím");
            return;
        }
        executor.execute(() -> {
            HttpURLConnection conn = null;
            try {
                conn = open(url);
                conn.setRequestProperty("Range", "bytes=0-0");
                int status = conn.getResponseCode();
                if (status != HttpURLConnection.HTTP_OK && status != HttpURLConnection.HTTP_PARTIAL) {
                    call.reject("HTTP " + status);
                    return;
                }
                long size = -1;
                String range = conn.getHeaderField("Content-Range"); // bytes 0-0/12586930
                if (range != null && range.contains("/")) {
                    try {
                        size = Long.parseLong(range.substring(range.lastIndexOf('/') + 1).trim());
                    } catch (NumberFormatException ignored) {
                    }
                }
                String contentType = conn.getContentType();
                JSObject ret = new JSObject();
                ret.put("lastModified", conn.getLastModified());
                ret.put("size", size);
                ret.put("contentType", contentType == null ? "" : contentType);
                call.resolve(ret);
            } catch (Exception e) {
                call.reject("Nem sikerült lekérdezni a frissítést", e);
            } finally {
                if (conn != null) conn.disconnect();
            }
        });
    }

    /** Telepíthet-e az app APK-t (Android 8+: „Ismeretlen alkalmazások telepítése” engedély). */
    @PluginMethod
    public void canInstall(PluginCall call) {
        JSObject ret = new JSObject();
        ret.put("allowed", canRequestInstalls());
        call.resolve(ret);
    }

    @PluginMethod
    public void openInstallSettings(PluginCall call) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            Intent intent = new Intent(
                Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                Uri.parse("package:" + getContext().getPackageName())
            );
            intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            getContext().startActivity(intent);
        }
        call.resolve();
    }

    /**
     * Letölti az APK-t a gyorsítótárba (cacheKey szerint; ha már ott van, nem tölti le újra),
     * és megmondja, hogy ugyanaz-e, mint a telepített (MD5).
     * Haladás: "downloadProgress" esemény { loaded, total } (bájt; total -1, ha ismeretlen).
     * Eredmény: { path, sameAsInstalled }.
     */
    @PluginMethod
    public void download(PluginCall call) {
        String url = call.getString("url");
        String cacheKey = call.getString("cacheKey", "latest");
        if (url == null || url.isEmpty()) {
            call.reject("Hiányzó letöltési cím");
            return;
        }
        executor.execute(() -> {
            try {
                File dir = new File(getContext().getCacheDir(), UPDATE_DIR);
                if (!dir.exists() && !dir.mkdirs()) {
                    throw new IllegalStateException("Nem sikerült létrehozni a letöltési mappát");
                }
                String name = "kovaszvarazs-update-" + cacheKey.replaceAll("[^A-Za-z0-9_-]", "") + ".apk";
                File apk = new File(dir, name);

                if (!apk.exists()) {
                    File[] old = dir.listFiles();
                    if (old != null) {
                        for (File f : old) {
                            //noinspection ResultOfMethodCallIgnored
                            f.delete();
                        }
                    }
                    download(url, apk);
                }

                File installed = new File(getContext().getApplicationInfo().sourceDir);
                JSObject ret = new JSObject();
                ret.put("path", apk.getAbsolutePath());
                ret.put("sameAsInstalled", md5(apk).equals(md5(installed)));
                call.resolve(ret);
            } catch (Exception e) {
                call.reject("Nem sikerült letölteni a frissítést", e);
            }
        });
    }

    /** A letöltött APK telepítőjének indítása (a download() által visszaadott path). */
    @PluginMethod
    public void install(PluginCall call) {
        String path = call.getString("path");
        File apk = path == null ? null : new File(path);
        File dir = new File(getContext().getCacheDir(), UPDATE_DIR);
        if (apk == null || !apk.exists() || !dir.equals(apk.getParentFile())) {
            call.reject("A letöltött frissítés nem található");
            return;
        }
        if (!canRequestInstalls()) {
            call.reject("Nincs engedély APK telepítésére", "INSTALL_NOT_ALLOWED");
            return;
        }
        try {
            Context ctx = getContext();
            Uri uri = FileProvider.getUriForFile(ctx, ctx.getPackageName() + ".fileprovider", apk);
            Intent intent = new Intent(Intent.ACTION_VIEW);
            intent.setDataAndType(uri, "application/vnd.android.package-archive");
            intent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION | Intent.FLAG_ACTIVITY_NEW_TASK);
            ctx.startActivity(intent);
            call.resolve();
        } catch (Exception e) {
            call.reject("Nem sikerült elindítani a telepítést", e);
        }
    }

    private boolean canRequestInstalls() {
        return Build.VERSION.SDK_INT < Build.VERSION_CODES.O
            || getContext().getPackageManager().canRequestPackageInstalls();
    }

    private static HttpURLConnection open(String url) throws Exception {
        HttpURLConnection conn = (HttpURLConnection) new URL(url).openConnection();
        conn.setInstanceFollowRedirects(true);
        conn.setConnectTimeout(15000);
        conn.setReadTimeout(30000);
        return conn;
    }

    private void download(String url, File target) throws Exception {
        File tmp = new File(target.getParentFile(), target.getName() + ".part");
        HttpURLConnection conn = open(url);
        long loaded = 0;
        long total;
        try {
            int status = conn.getResponseCode();
            if (status != HttpURLConnection.HTTP_OK) {
                throw new IllegalStateException("HTTP " + status);
            }
            String contentType = conn.getContentType();
            if (contentType != null && contentType.startsWith("text/html")) {
                // Drive figyelmeztető / hibaoldal APK helyett (pl. megszűnt a megosztás).
                throw new IllegalStateException("A Drive nem az APK-t adta vissza (" + contentType + ")");
            }
            total = conn.getContentLengthLong();
            int lastPercent = -1;
            try (InputStream in = conn.getInputStream(); OutputStream out = new FileOutputStream(tmp)) {
                byte[] buffer = new byte[64 * 1024];
                int read;
                while ((read = in.read(buffer)) != -1) {
                    out.write(buffer, 0, read);
                    loaded += read;
                    int percent = total > 0 ? (int) (loaded * 100 / total) : -1;
                    if (percent != lastPercent) {
                        lastPercent = percent;
                        JSObject progress = new JSObject();
                        progress.put("loaded", loaded);
                        progress.put("total", total);
                        notifyListeners("downloadProgress", progress);
                    }
                }
            }
        } finally {
            conn.disconnect();
        }
        if (total > 0 && loaded != total) {
            //noinspection ResultOfMethodCallIgnored
            tmp.delete();
            throw new IllegalStateException("Hiányos letöltés (" + loaded + " / " + total + " bájt)");
        }
        if (!tmp.renameTo(target)) {
            throw new IllegalStateException("Nem sikerült menteni a letöltött fájlt");
        }
    }

    private static String md5(File file) throws Exception {
        MessageDigest digest = MessageDigest.getInstance("MD5");
        try (InputStream in = new FileInputStream(file)) {
            byte[] buffer = new byte[64 * 1024];
            int read;
            while ((read = in.read(buffer)) != -1) {
                digest.update(buffer, 0, read);
            }
        }
        StringBuilder sb = new StringBuilder();
        for (byte b : digest.digest()) {
            sb.append(String.format("%02x", b));
        }
        return sb.toString();
    }
}
