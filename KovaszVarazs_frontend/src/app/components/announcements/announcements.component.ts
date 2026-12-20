import { Component, OnInit } from '@angular/core';
import { DataService } from '../../services/data.service';
import { AnnouncementModel } from '../../../models/announcementModel';

const DISMISSED_KEY = 'kv_dismissed_announcements';

// Az aktuálisan érvényes közlemények bezárható dobozokban (főoldal, rendelés oldal).
// A bezárás csak az adott munkamenetre (böngészőfülre) szól; új megnyitáskor újra látszik.
@Component({
  selector: 'app-announcements',
  templateUrl: './announcements.component.html',
  styleUrl: './announcements.component.css',
})
export class AnnouncementsComponent implements OnInit {
  constructor(private dataService: DataService) {}

  announcements: AnnouncementModel[] = [];

  ngOnInit() {
    // A korábbi, tartós bezárás nyoma (localStorage) már nem kell.
    try {
      localStorage.removeItem(DISMISSED_KEY);
    } catch {}
    this.dataService.getActiveAnnouncements().subscribe({
      next: (list) => {
        const dismissed = this.readDismissed();
        this.announcements = list.filter(
          (a) => !dismissed.includes(this.key(a)),
        );
      },
      error: (err) => console.error('Hiba a közlemények betöltésekor:', err),
    });
  }

  dismiss(a: AnnouncementModel) {
    this.announcements = this.announcements.filter((x) => x.id !== a.id);
    const dismissed = this.readDismissed();
    dismissed.push(this.key(a));
    try {
      // Csak az utolsó 50-et tartjuk meg, hogy ne nőjön a végtelenségig.
      sessionStorage.setItem(DISMISSED_KEY, JSON.stringify(dismissed.slice(-50)));
    } catch {}
  }

  private key(a: AnnouncementModel): string {
    return `${a.id}:${a.updated_at ?? ''}`;
  }

  private readDismissed(): string[] {
    try {
      const raw = JSON.parse(sessionStorage.getItem(DISMISSED_KEY) ?? '[]');
      return Array.isArray(raw) ? raw : [];
    } catch {
      return [];
    }
  }
}
