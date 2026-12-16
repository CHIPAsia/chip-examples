import {
  Controller,
  Get,
  Post,
  Render,
  Res,
  HttpStatus,
  Req,
  Query,
  HttpException,
  RawBodyRequest,
  Session,
} from "@nestjs/common";
import { PRODUCTS } from "../constants/index";
import { Request, Response } from "express";
import { OrderService } from "./order/service/order.service";
import { default as Chip } from "Chip";
@Controller()
export class AppController {
  constructor(private orderService: OrderService) {}

  @Get()
  @Render("index")
  async root(
    @Query() query,
    @Session() session: Record<string, any>
  ): Promise<any> {
    const product = PRODUCTS[Math.floor(Math.random() * PRODUCTS.length)];
    session.product = product;

    // get order from db
    const orders = await this.orderService.order();

    return {
      isSuccess: query["status"] === "success",
      isFail: query["status"] === "fail",
      form: {
        title: product.title,
        email: "no-reply@chip-in.asia",
        price: product.price,
      },
      orders: {
        data: orders.slice(0, 4).map((order) => {
          return {
            ...order,
            product_price: order.product_price / 100,
            isPaid: ["purchase.paid", "paid"].includes(order.status),
            isFailPay: ["purchase.payment_failure", "error"].includes(
              order.status
            ),
          };
        }),
        metadata: { total: orders.length, moreThan4: orders.length > 4 },
      },
    };
  }

  @Get("/cc_form")
  @Render("cc_form")
  async cc_form(@Query() query, @Res() res: Response, @Session() session: Record<string, any>): Promise<any> {
    // get & delete session direct post url
    const direct_post_url = session.direct_post_url
    // if session not exist
    if (direct_post_url === undefined) {
      res.redirect('/')
    }
    
    session.destroy()
    // else
    return {
      direct_post_url: direct_post_url
    }
  }

  @Post("/payment")
  async payment(@Req() req: Request, @Res() res: Response, @Session() session: Record<string, any>) {
    const inputs = req.body || {};
    const selectedProduct = session.product;

    if (!selectedProduct) {
      res.status(422).send("No product selected");
      return;
    }

    const customerEmail = inputs["client_email"];
    if (!customerEmail || !/^\S+@\S+\.\S+$/.test(customerEmail)) {
      res.status(422).send("Invalid email");
      return;
    }

    const price_in_cent = Math.round(parseFloat(selectedProduct.price) * 100);
    if (!Number.isFinite(price_in_cent) || price_in_cent <= 0) {
      res.status(422).send("Invalid product price");
      return;
    }

    // create order
    const order = await this.orderService.createOrder({
      product_name: selectedProduct.title,
      product_price: price_in_cent,
      customer_email: customerEmail,
      currency: "MYR",
    });

    // setup api payload
    Chip.ApiClient.instance.basePath = process.env.CHIP_ENDPOINT;
    Chip.ApiClient.instance.token = process.env.CHIP_API_KEY;
    const apiInstance = new Chip.PaymentApi();

    const client = new Chip.ClientDetails(order.customer_email);
    const product = new Chip.Product(order.product_name, order.product_price);
    const details = new Chip.PurchaseDetails([product]);
    const purchase = new Chip.Purchase();
    purchase.success_redirect = "http://localhost:3000?status=success";
    purchase.failure_redirect = "http://localhost:3000?status=fail";
    purchase.success_callback = `${process.env.BASE_URL_FOR_WEBHOOK}/api/callback/payment-success`;
    purchase.brand_id = process.env.CHIP_BRAND_ID;
    purchase.reference = String(order.id);
    purchase.client = client;
    purchase.purchase = details;

    apiInstance.purchasesCreate(purchase, async (error, data, response) => {
      if (error) {
        console.log("API call failed. Error:");
        console.error(error);
        res.redirect("http://localhost:3000?status=fail");
      } else {

        if (inputs?.is_direct_post !== undefined && inputs.is_direct_post === 'true') {
          // set session to store direct post url
          session.direct_post_url = data.direct_post_url

          // redirect to cc_form
          res.redirect('/cc_form')
        } else {
          // extract & save transaction id from checkout_url
          await this.orderService.updateOrderTxnId(order.id, data.id);
          // redirect to payment gateway
          res.redirect(data.checkout_url);
        }
      }
    });
  }
}

@Controller()
export class CallbackController {
  constructor(private orderService: OrderService) {}

  @Post("/api/callback/payment-success")
  async paymentSuccess(
    @Req() req: RawBodyRequest<Request>,
    @Res() res: Response
  ) {
    let signature: string;
    let content: any;

    const apiInstance = new Chip.PaymentApi();

    try {
      signature = req.get("X-Signature");
      content = req.rawBody;
    } catch (error) {
      throw new HttpException(error.message, 400);
    }

    if (!signature || !content) {
      throw new HttpException("X-Signature header or body missing", 400);
    }

    const fetcher = await fetch(
      "https://gate.chip-in.asia/api/v1/public_key/",
      {
        headers: {
          Authorization: `Bearer ${process.env.CHIP_API_KEY}`,
        },
      }
    );
    if (!fetcher.ok) {
      throw new HttpException("Failed to fetch public key", 502);
    }
    const pub_key = (await fetcher.json()).toString();
    
    const is_verified = apiInstance.verify(
      content,
      Buffer.from(signature, "base64"),
      pub_key
    );

    if (!is_verified) {
      console.log("CALLBACK: X-Signature Mismatch");
      throw new HttpException("X-Signature Mismatch", 400);
    }

    console.log("CALLBACK: X-Signature Ok!");
    await this.orderService.applyPaymentStatus(req.body.id, req.body.status, req.body);
    res.status(HttpStatus.OK).json({
      message: "CALLBACK OK!",
    });
  }
}

@Controller()
export class WebhookController {
  constructor(private orderService: OrderService) {}

  @Post("/api/webhook/payment")
  async paymentSuccess(@Req() req: RawBodyRequest<Request>, @Res() res: Response) {
    let signature: string;
    let content: any;
    const pub_key = process.env.CHIP_PUBLIC_KEY_FOR_WEBHOOK;
    const apiInstance = new Chip.PaymentApi();

    try {
      signature = req.get("X-Signature");
      content = req.rawBody;
    } catch (error) {
      throw new HttpException(error.message, 400);
    }

    if (!signature || !content) {
      throw new HttpException("X-Signature header or body missing", 400);
    }

    const is_verified = apiInstance.verify(
      content,
      Buffer.from(signature, "base64"),
      pub_key
    );

    if (!is_verified) {
      console.log("CALLBACK: X-Signature Mismatch");
      throw new HttpException("X-Signature Mismatch", 400);
    }

    console.log("WEBHOOK: X-Signature Ok!");
    await this.orderService.applyPaymentStatus(req.body.id, req.body.event_type, req.body);
    res.status(HttpStatus.OK).json({
      message: "WEBHOOK OK!",
    });
  }
}
