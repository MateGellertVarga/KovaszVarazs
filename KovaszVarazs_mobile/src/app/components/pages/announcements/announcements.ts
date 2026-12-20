import { ChangeDetectorRef, Component } from '@angular/core';
import { DataService } from 'src/app/services/data.service';
import { ModalNavbarService } from 'src/app/services/modal-navbar.service';
import { AnnouncementModel } from 'src/models/announcementModel';
import {
  IonHeader,
  IonToolbar,
  IonButtons,
  IonTitle,
  IonButton,
  IonIcon,
  IonContent,
  IonList,
  IonItem,
  IonCard,
  IonCardContent,
  IonMenuButton,
  IonRefresher,
  IonRefresherContent,
  AlertController,
} from '@ionic/angular/standalone';
import { addIcons } from 'ionicons';
import { add } from 'ionicons/icons';
import { AnnouncementModalComponent } from '../../modals/announcement-modal/announcement-modal.component';

type AnnouncementStatus = 'active' | 'upcoming' | 'expired';

@Component({
  selector: 'app-announcements',
  templateUrl: './announcements.html',
  imports: [
    IonCardContent,
    IonCard,
    IonItem,
    IonList,
    IonContent,
    IonIcon,
    IonButton,
    IonTitle,
    IonButtons,
    IonToolbar,
    IonHeader,
    IonMenuButton,
    IonRefresher,
    IonRefresherContent,
    AnnouncementModalComponent,
  ],
})
export class Announcements {
  announcements: AnnouncementModel[] = [];
  editing: AnnouncementModel | null = null;
  isLoading: boolean = true;

  readonly statusLabels: Record<AnnouncementStatus, string> = {
    active: 'Látható',
    upcoming: 'Közelgő',
    expired: 'Lejárt',
  };

  constructor(
    private dataService: DataService,
    private modalNavbarService: ModalNavbarService,
    private changeDetectorRef: ChangeDetectorRef,
    private alertController: AlertController
  ) {
    addIcons({ add });
  }

  ionViewWillEnter() {
    this.loadData();
  }

  loadData(event?: CustomEvent) {
    this.dataService.getAnnouncements().subscribe({
      next: (data) => {
        this.announcements = data;
        this.sort();
        this.isLoading = false;
        this.changeDetectorRef.detectChanges();
        (event?.target as HTMLIonRefresherElement | undefined)?.complete();
      },
      error: (err) => {
        console.error('Hiba a közlemények betöltésekor:', err);
        this.isLoading = false;
        (event?.target as HTMLIonRefresherElement | undefined)?.complete();
      },
    });
  }

  status(a: AnnouncementModel): AnnouncementStatus {
    const today = this.toDateString(new Date());
    if (a.ends_on < today) return 'expired';
    if (a.starts_on > today) return 'upcoming';
    return 'active';
  }

  /** yyyy-MM-dd → yyyy.MM.dd */
  formatDate(d: string): string {
    return d.split('-').join('.');
  }

  newAnnouncement() {
    const end = new Date();
    end.setDate(end.getDate() + 7);
    this.editing = {
      id: 0,
      message: '',
      starts_on: this.toDateString(new Date()),
      ends_on: this.toDateString(end),
    };
    this.modalNavbarService.openModal();
  }

  modify(a: AnnouncementModel) {
    this.editing = { ...a };
    this.modalNavbarService.openModal();
  }

  onSaved(saved: AnnouncementModel) {
    const index = this.announcements.findIndex((a) => a.id === saved.id);
    if (index !== -1) this.announcements[index] = saved;
    else this.announcements.push(saved);
    this.sort();
    this.editing = null;
    this.changeDetectorRef.detectChanges();
  }

  onCanceled() {
    this.editing = null;
  }

  async delete(a: AnnouncementModel) {
    const alert = await this.alertController.create({
      header: 'Törlés',
      message: 'Biztosan törölni szeretnéd a közleményt?',
      buttons: [
        { text: 'Mégse', role: 'cancel' },
        { text: 'Törlés', role: 'confirm' },
      ],
    });
    await alert.present();

    const { role } = await alert.onDidDismiss();
    if (role !== 'confirm') return;

    this.dataService.deleteAnnouncement(a.id).subscribe({
      next: () => {
        this.announcements = this.announcements.filter((x) => x.id !== a.id);
        this.changeDetectorRef.detectChanges();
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
