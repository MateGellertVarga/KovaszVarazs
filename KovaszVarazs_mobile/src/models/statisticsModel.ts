export interface StatisticsModel {
  sales: {
    all: SaleQuantityModel[];
    paid: SaleModel[];
  };
  costs: CostModel[];
}

export interface SaleQuantityModel {
  product_id: number;
  product_name: string;
  quantity: number;
}

export interface SaleModel extends SaleQuantityModel {
  income: number;
}

export interface TopCustomerModel {
  customer_id: number;
  name: string;
  is_registered: boolean;
  order_count: number;
  total_quantity: number;
  total_paid: number;
}

export interface TopCustomersModel {
  customers: TopCustomerModel[];
}

export interface CostModel {
  id: number;
  month: string;
  name: string;
  amount: number;
}
