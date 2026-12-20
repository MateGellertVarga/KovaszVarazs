import { Injectable } from '@angular/core';
import {
  Capacitor,
  PluginListenerHandle,
  registerPlugin,
} from '@capacitor/core';
import {
  AlertController,
  LoadingController,
  ToastController,
} from '@ionic/angular/standalone';
import { ConfigService } from './config.service';

interface InstallInfo {
  versionName: string;
  versionCode: number;
  /** ms, a telepítés / utolsó frissítés ideje */
  lastUpdateTime: number;
  isDebug: boolean;
}

interface RemoteInfo {
  /** ms, a Drive-on lévő fájl Last-Modified ideje (0, ha ismeretlen) */
  lastModified: number;
  /** bájt, -1 ha ismeretlen */
  size: number;
  contentType: string;
}

interface AppUpdatePlugin {
  getInstallInfo(): Promise<InstallInfo>;
  getRemoteInfo(options: { url: string }): Promise<RemoteInfo>;
  canInstall(): Promise<{ allowed: boolean }>;
  openInstallSettings(): Promise<void>;
  download(options: {
    url: string;
    cacheKey: string;
  }): Promise<{ path: string; sameAsInstalled: boolean }>;
  install(options: { path: string }): Promise<void>;
  addListener(
    eventName: 'downloadProgress',
    listener: (p: { loaded: number; total: number }) => void,
  ): Promise<PluginListenerHandle>;
}

const AppUpdate = registerPlugin<AppUpdatePlugin>('AppUpdate');

/** Ennyi időn belül visszatérve (pl. a telepítő bezárása után) nem ellenőrzünk újra. */
const RECHECK_INTERVAL_MS = 10 * 60 * 1000;
/** Az a Drive-os Last-Modified, amelyről letöltés után kiderült, hogy azonos a telepítettel. */
const SAME_AS_INSTALLED_KEY = 'kv_update_same_as_installed';

/**
 * Önfrissítés a Google Drive gyökerében lévő kovaszvarazs-release.apk-ból
 * (nyilvános, „bárki, aki rendelkezik a linkkel” megosztás; API-kulcs nem kell).
 *
 * Frissebb a Drive-on lévő verzió, ha később módosult, mint ahogy az appot telepítették.
 * Ilyenkor letölti; ha a tartalma megegyezik a telepítettel, nem telepít (és többet nem
 * tölti le), különben elindítja a rendszer telepítőjét.
 * Debug buildben (Android Studióból futtatva) és böngészőben nem csinál semmit.
 */
@Injectable({ providedIn: 'root' })
export class AppUpdateService {
  constructor(
    private configService: ConfigService,
    private alertController: AlertController,
    private loadingController: LoadingController,
    private toastController: ToastController,
  ) {}

  private running = false;
  private lastCheck = 0;
  private waitingForPermission = false;

  get isConfigured(): boolean {
    return !!this.configService.appUpdate.driveFileId;
  }

  private get downloadUrl(): string {
    const id = encodeURIComponent(this.configService.appUpdate.driveFileId);
    return `https://drive.usercontent.google.com/download?id=${id}&export=download&confirm=t`;
  }

  /** Indításkor és visszatéréskor hívandó; a hibákat elnyeli (a frissítés nem akaszthatja meg az appot). */
  async checkForUpdate(): Promise<void> {
    if (Capacitor.getPlatform() !== 'android' || !this.isConfigured) return;
    if (this.running) return;
    if (
      !this.waitingForPermission &&
      Date.now() - this.lastCheck < RECHECK_INTERVAL_MS
    ) {
      return;
    }

    this.running = true;
    this.waitingForPermission = false;
    this.lastCheck = Date.now();
    try {
      const info = await AppUpdate.getInstallInfo();
      if (info.isDebug) return;

      const remote = await AppUpdate.getRemoteInfo({ url: this.downloadUrl });
      if (!remote.lastModified || remote.contentType.startsWith('text/html')) {
        console.warn('Frissítés: a Drive nem az APK-t adta vissza', remote);
        return;
      }
      if (remote.lastModified <= info.lastUpdateTime) return;
      if (localStorage.getItem(SAME_AS_INSTALLED_KEY) === String(remote.lastModified)) {
        return;
      }

      const downloaded = await this.download(remote);
      if (!downloaded) return;
      if (downloaded.sameAsInstalled) {
        localStorage.setItem(SAME_AS_INSTALLED_KEY, String(remote.lastModified));
        return;
      }

      const { allowed } = await AppUpdate.canInstall();
      if (!allowed) {
        await this.askInstallPermission();
        return;
      }
      await AppUpdate.install({ path: downloaded.path });
    } catch (err) {
      console.error('Frissítés sikertelen:', err);
    } finally {
      this.running = false;
    }
  }

  private async download(
    remote: RemoteInfo,
  ): Promise<{ path: string; sameAsInstalled: boolean } | null> {
    const loading = await this.loadingController.create({
      message: 'Új verzió letöltése…',
      backdropDismiss: false,
    });
    await loading.present();
    const handle = await AppUpdate.addListener('downloadProgress', (p) => {
      const total = p.total > 0 ? p.total : remote.size;
      if (total > 0) {
        const percent = Math.min(100, Math.round((p.loaded / total) * 100));
        loading.message = `Új verzió letöltése… ${percent}%`;
      }
    });

    try {
      return await AppUpdate.download({
        url: this.downloadUrl,
        cacheKey: String(remote.lastModified),
      });
    } catch (err) {
      console.error('Frissítés letöltése sikertelen:', err);
      const toast = await this.toastController.create({
        message: 'Nem sikerült letölteni a frissítést.',
        duration: 3000,
        position: 'bottom',
        color: 'danger',
      });
      await toast.present();
      return null;
    } finally {
      await handle.remove();
      await loading.dismiss();
    }
  }

  private async askInstallPermission(): Promise<void> {
    const alert = await this.alertController.create({
      header: 'Új verzió érhető el',
      message:
        'A frissítés telepítéséhez engedélyezd a Kovászvarázs appnak az ismeretlen alkalmazások telepítését, majd lépj vissza.',
      buttons: [
        { text: 'Később', role: 'cancel' },
        {
          text: 'Beállítások',
          handler: () => {
            this.waitingForPermission = true;
            AppUpdate.openInstallSettings();
          },
        },
      ],
    });
    await alert.present();
  }
}
