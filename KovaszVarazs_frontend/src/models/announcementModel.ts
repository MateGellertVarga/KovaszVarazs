export interface AnnouncementModel {
  id: number;
  message: string;
  /** yyyy-MM-dd, beleértve */
  starts_on: string;
  /** yyyy-MM-dd, beleértve */
  ends_on: string;
  updated_at?: string;
}
