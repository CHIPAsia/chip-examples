class PaymentController < ApplicationController
  skip_before_action :verify_authenticity_token, only: [:callbackPaymentSuccess, :webhookPayment]
  before_action :signature_header_exist, only: [:callbackPaymentSuccess, :webhookPayment]

  def index
    @status = params[:status]

    product = Product.SAMPLE_PRODUCT[rand(1..19)]
    session[:sample_product] = { "title" => product[:title], "price" => product[:price] }
    @form = {
      title: product[:title],
      email: "no-reply@chip-in.asia",
      price: product[:price],
    }

    @orders = Order
      .order("orders.created_at DESC")
      .page(params[:page] || 1)
      .per(params[:limit] || 4)

    @count = @orders.total_count
  end

  def cc_form
    if !flash[:direct_post_url].present?
      redirect_to action: 'index'
    end
  end

  def create
    product = session[:sample_product]
    if product.blank?
      redirect_to action: 'index', payment_status: "fail"
      return
    end

    record = Order.new
    record.customer_email = permitted_params[:customer_email]
    record.product_name = product["title"]
    record.product_price = product["price"].to_f * 100
    record.currency = "MYR"

    if record.save
      status = "success"
    else
      status = "fail"
    end

    # Make request to Chip
    client = Chip::Models::ClientDetail.new
    client.email = record.customer_email

    product = Chip::Models::Product.new
    product.name = record.product_name
    product.price = record.product_price

    details = Chip::Models::PurchaseDetail.new
    details.products = [product]

    purchase = Chip::Models::Purchase.new
    purchase.order_id = record.id
    purchase.reference = record.id.to_s
    purchase.client = client
    purchase.purchase = details
    purchase.brand_id = ENV['CHIP_BRAND_ID']
    purchase.success_redirect = "http://localhost:3000?status=success"
    purchase.failure_redirect = "http://localhost:3000?status=fail"
    purchase.success_callback = ENV['BASE_URL_FOR_WEBHOOK'] + "/api/callback/payment-success"

    result = ChipApiService.new(ENV['CHIP_BRAND_ID'], ENV['CHIP_API_KEY'], ENV['CHIP_ENDPOINT']).createPurchase(purchase)
    
    if result == nil
      redirect_to action: 'index', payment_status: "fail"
      return
    end

    record.txn_id = result["id"]
    record.save

    if permitted_params[:is_direct_post] && result['direct_post_url'].present?
      flash[:direct_post_url] = result['direct_post_url']
      redirect_to action: 'cc_form'
      return
    end

    redirect_to result["checkout_url"], allow_other_host: true
  end

  def callbackPaymentSuccess
    publicKey = @api.getPublicKey
    return unless verify_signature(publicKey)

    payload = webhook_payload
    return unless update_order_status(payload, payload["status"])
    render json: {"status" => "CALLBACK: OK"}, status: 200
  end

  def webhookPayment
    publicKey = ENV['CHIP_PUBLIC_KEY_FOR_WEBHOOK']
    return unless verify_signature(publicKey)

    payload = webhook_payload
    return unless update_order_status(payload, payload["event_type"])
    render json: {"status" => "WEBHOOK: OK"}, status: 200
  end

  private

  def permitted_params
    params.permit(:customer_email, :is_direct_post)
  end
  
  def signature_header_exist
    headers = request.headers
    unless headers['X-Signature'].present?
      render json: {"error" => "X-Signature header missing"}, status: 400
    end
    @signature = headers['X-Signature']
    @api = ChipApiService.new(ENV['CHIP_BRAND_ID'], ENV['CHIP_API_KEY'], ENV['CHIP_ENDPOINT'])
  end

  def verify_signature(publicKey)
    verified = @api.verify(request.raw_post, @signature, publicKey)
    if !verified
      render json: {"error" => "X-Signature Mismatch"}, status: 400
      return false
    end
    true
  end

  def webhook_payload
    JSON.parse(request.raw_post)
  rescue JSON::ParserError
    {}
  end

  def update_order_status(payload, status)
    record = Order.where(["txn_id = ?", payload["id"]]).order(created_at: :desc).first
    if record.nil?
      render json: {"error" => "Record for transaction ID: #{payload["id"]} not found"}, status: 404
      return false
    end

    if payload["reference"].to_s != record.id.to_s
      render json: {"error" => "Reference mismatch"}, status: 400
      return false
    end

    brand = ENV['CHIP_BRAND_ID'].to_s
    if brand.present? && payload["brand_id"].to_s != brand
      render json: {"error" => "Brand mismatch"}, status: 400
      return false
    end

    allowed = %w[paid failed error pending cancelled purchase.paid purchase.payment_failure purchase.cancelled]
    if !status.is_a?(String) || !allowed.include?(status)
      render json: {"error" => "Invalid status"}, status: 400
      return false
    end

    purchase = payload["purchase"].is_a?(Hash) ? payload["purchase"] : {}
    payment = payload["payment"].is_a?(Hash) ? payload["payment"] : {}
    amount = purchase.key?("total") ? purchase["total"] : payment["amount"]
    currency = purchase.key?("currency") ? purchase["currency"] : payment["currency"]

    if amount.nil? || amount.to_f.round != record.product_price.to_f.round
      render json: {"error" => "Amount mismatch"}, status: 400
      return false
    end

    if currency.to_s.upcase != record.currency.to_s.upcase
      render json: {"error" => "Currency mismatch"}, status: 400
      return false
    end

    paid = %w[paid purchase.paid]
    if paid.include?(record.status)
      return true
    end

    record.status = status
    record.save
    true
  end
end
