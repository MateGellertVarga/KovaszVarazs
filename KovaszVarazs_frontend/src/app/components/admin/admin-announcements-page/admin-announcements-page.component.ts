import { Component, OnInit } from '@angular/core';
import { NavbarComponent } from '../../navbar/navbar.component';
import { AdminPageHeaderComponent } from '../admin-page-header/admin-page-header.component';
import { AdminAnnouncementModalComponent } from '../admin-announcement-modal/admin-announcement-modal.component';
import { DataService } from '../../../services/data.service';
import { ConfirmService } from '../../../services/confirm.service';
import { AnnouncementModel } from '../../../../models/announcementModel';

export type AnnouncementStatus = 'active' | 'upcoming' | 'expired';

@Component({
  selector: 'app-admin-announcements-page',
  imports: [
    NavbarComponent,
    AdminPageHeaderComponent,
    AdminAnnouncementModalComponent,
  ],
  templateUrl: './admin-announcements-page.component.html',
})
export class AdminAnnouncementsPageComponent implements OnInit {
  constructor(
    private dataService: DataService,
    private confirmService: ConfirmService,
  ) {}

  isLoading = true;
  announcements: AnnouncementModel[] = [];
  editing: AnnouncementModel | null = null;

  readonly statusLabels: Record<AnnouncementStatus, string> = {
    active: 'Látható',
    upcoming: 'Közelgő',
    expired: 'Lejárt',
  };

  ngOnInit() {
    this.loadData();
  }

  loadData() {
    this.isLoading = true;
    this.dataService.getAnnouncements().subscribe({
      next: (data) => {
        this.announcements = data;
        this.sort();
        this.isLoading = false;
      },
      error: (err) => {
        console.error('Hiba a közlemények betöltésekor:', err);
        this.isLoading = false;
      },
    });
  }

  /** yyyy-MM-dd → yyyy.MM.dd */
  formatDate(d: string): string {
    return d.replaceAll('-', '.');
  }

  status(a: AnnouncementModel): AnnouncementStatus {
    const today = this.toDateString(new Date());
    if (a.ends_on < today) return 'expired';
    if (a.starts_on > today) return 'upcoming';
    return 'active';
  }

  newAnnouncement() {
    const start = new Date();
    const end = new Date();
    end.setDate(end.getDate() + 7);
    this.editing = {
      id: 0,
      message: '',
      starts_on: this.toDateString(start),
      ends_on: this.toDateString(end),
    };
  }

  modify(a: AnnouncementModel) {
    this.editing = { ...a };
  }

  onSaved(saved: AnnouncementModel) {
    const index = this.announcements.findIndex((a) => a.id === saved.id);
    if (index !== -1) this.announcements[index] = saved;
    else this.announcements.push(saved);
    this.sort();
    this.editing = null;
  }

  async delete(a: AnnouncementModel) {
    const confirmed = await this.confirmService.ask({
      title: 'Törlés',
      message: 'Biztosan törölni szeretnéd a közleményt?',
      confirmLabel: 'Törlés',
    });
    if (!confirmed) return;

    this.dataService.deleteAnnouncement(a.id).subscribe({
      next: () => {
        this.announcements = this.announcements.filter((x) => x.id !== a.id);
      },
      error: (err) => console.error('Törlés sikertelen:', err),
    });
  }

  // Látható → közelgő → lejárt, csoporton belül kezdés szerint (a lejártak a legújabbal elöl).
  private sort() {
    const order: Record<AnnouncementStatus, number> = {
      active: 0,
      upcoming: 1,
      expired: 2,
    };
    this.announcements.sort((a, b) => {
      const sa = this.status(a);
      const sb = this.status(b);
      if (sa !== sb) return order[sa] - order[sb];
      const cmp = a.starts_on.localeCompare(b.starts_on);
      return sa === 'expired' ? -cmp : cmp;
    });
  }

  private toDateString(d: Date): string {
    const m = (d.getMonth() + 1).toString().padStart(2, '0');
    const day = d.getDate().toString().padStart(2, '0');
    return `${d.getFullYear()}-${m}-${day}`;
  }
}
