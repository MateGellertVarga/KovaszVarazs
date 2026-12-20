import { Injectable } from '@angular/core';
import { environment } from 'src/environments/environment';
import { appEnv } from 'src/environments/app-env';

@Injectable({
  providedIn: 'root',
})
export class ConfigService {
  constructor() {}

  apiUrl = 'https://kovaszvarazs-backend-bhsorj.laravel.cloud/api';
  //apiUrl = 'http://localhost:8000/api';
  // Önfrissítés: a Drive gyökerében lévő kovaszvarazs-release.apk azonosítója.
  // A .env DRIVE_APK_FILE_ID értékéből jön (scripts/set-env.js), nincs a repóban.
  // Üres érték esetén az ellenőrzés kimarad.
  appUpdate = {
    driveFileId: appEnv.driveApkFileId,
  };

  reverb = {
    appKey: environment.reverb?.appKey || '',
    host: environment.reverb?.host || '',
    port: environment.reverb?.port || '',
    scheme: environment.reverb?.scheme || '',
    cluster: environment.reverb?.cluster || 'mt1',
  };
}
