import { BadRequestException, Injectable, NotFoundException } from "@nestjs/common";
import { OrderEntity } from "../order.entity";
import { Repository } from "typeorm";
import { InjectRepository } from "@nestjs/typeorm";

@Injectable()
export class OrderService {
  constructor(
    @InjectRepository(OrderEntity)
    private orderRepository: Repository<OrderEntity>
  ) {}

  async order(): Promise<OrderEntity[]> {
    return await this.orderRepository.find({ order: { createdDate: "DESC" } });
  }

  async createOrder(order: {
    product_name: string;
    product_price: number;
    customer_email: string;
    currency: string;
  }): Promise<OrderEntity> {
    return await this.orderRepository.save(order);
  }

  async updateOrderTxnId(orderId: any, txnId: string): Promise<OrderEntity> {
    const order = await this.orderRepository.findOne({
      where: { id: orderId },
    });

    if (!order) {
      throw new NotFoundException();
    }
    order.txn_id = txnId;

    await this.orderRepository.update(orderId, order);

    return order;
  }

  async applyPaymentStatus(txnId: any, status: any, payload: any): Promise<OrderEntity> {
    const order = await this.orderRepository.findOne({
      where: { txn_id: txnId },
    });

    if (!order) {
      throw new NotFoundException("Order not found");
    }

    const reference = String(payload?.reference ?? "");
    if (!reference || reference !== String(order.id)) {
      throw new BadRequestException("Reference mismatch");
    }

    const brand = process.env.CHIP_BRAND_ID;
    if (brand && String(payload?.brand_id ?? "") !== String(brand)) {
      throw new BadRequestException("Brand mismatch");
    }

    const allowed = [
      "paid",
      "failed",
      "error",
      "pending",
      "cancelled",
      "purchase.paid",
      "purchase.payment_failure",
      "purchase.cancelled",
    ];
    if (typeof status !== "string" || !allowed.includes(status)) {
      throw new BadRequestException("Invalid status");
    }

    const amount = payload?.purchase?.total ?? payload?.payment?.amount;
    const expected = Math.round(Number(order.product_price));
    if (!Number.isFinite(Number(amount)) || Math.round(Number(amount)) !== expected) {
      throw new BadRequestException("Amount mismatch");
    }

    const currency = payload?.purchase?.currency ?? payload?.payment?.currency;
    if (!currency || String(currency).toUpperCase() !== String(order.currency || "MYR").toUpperCase()) {
      throw new BadRequestException("Currency mismatch");
    }

    const paid = ["paid", "purchase.paid"];
    const currentPaid = paid.includes(order.status);
    const incomingPaid = paid.includes(status);
    if (currentPaid) {
      return order;
    }

    order.status = status;

    await this.orderRepository.update(order.id, order);

    return order;
  }
}
