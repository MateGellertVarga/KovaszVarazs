import { Component, EventEmitter, Input, Output } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { DataService } from '../../../services/data.service';
import { AnnouncementModel } from '../../../../models/announcementModel';
import { AdminModalComponent } from '../admin-modal/admin-modal.component';

@Component({
  selector: 'app-admin-announcement-modal',
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './admin-announcement-modal.component.html',
})
export class AdminAnnouncementModalComponent {
  @Input() announcement: AnnouncementModel | null = null;
  @Output() canceled = new EventEmitter<void>();
  @Output() saved = new EventEmitter<AnnouncementModel>();

  constructor(private dataService: DataService) {}

  isSaving = false;
  errorMessage = '';

  save() {
    const a = this.announcement;
    if (!a || !this.checkRequiredFields(a)) return;

    this.isSaving = true;
    const request =
      a.id != 0
        ? this.dataService.updateAnnouncement(a.id, a)
        : this.dataService.addAnnouncement(a);
    request.subscribe({
      next: (saved) => {
        this.isSaving = false;
        this.saved.emit(saved);
      },
      error: (error: any) => {
        this.isSaving = false;
        const errors = error.error?.errors;
        this.errorMessage = errors
          ? (Object.values(errors).flat() as string[]).join('\n')
          : (error.error?.message ?? error.message);
      },
    });
  }

  private checkRequiredFields(a: AnnouncementModel): boolean {
    const errors: string[] = [];
    if (!a.message?.trim()) errors.push('A közlemény szövege kötelező!');
    if (!a.starts_on) errors.push('A kezdő dátum kötelező!');
    if (!a.ends_on) errors.push('A záró dátum kötelező!');
    if (a.starts_on && a.ends_on && a.ends_on < a.starts_on) {
      errors.push('A záró dátum nem lehet a kezdő dátum előtt!');
    }
    this.errorMessage = errors.join('\n');
    return errors.length === 0;
  }
}
