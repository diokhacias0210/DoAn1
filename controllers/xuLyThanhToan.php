<?php

session_start();
require_once __DIR__ . '/../includes/ketnoi.php';
header('Content-Type: application/json; charset=utf-8'); // Luôn trả về JSON

function send_json_error($message)
{
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

// KIỂM TRA ĐĂNG NHẬP VÀ GIỎ HÀNG THANH TOÁN
if (!isset($_SESSION['IdTaiKhoan'])) {
    send_json_error('Bạn cần đăng nhập để đặt hàng.');
}
if (!isset($_SESSION['checkout_cart']) || empty($_SESSION['checkout_cart']['items'])) {
    send_json_error('Giỏ hàng thanh toán của bạn đang trống hoặc đã hết hạn.');
}

$idUser = $_SESSION['IdTaiKhoan'];
$checkout_cart = $_SESSION['checkout_cart'];
$cart_items = $checkout_cart['items']; // Lấy danh sách item từ session

//  LẤY DỮ LIỆU TỪ FORM POST
$payment_method = $_POST['PhuongThucTT'] ?? 'Tiền mặt';
$address = trim($_POST['DiaChiGiao'] ?? '');
$note = trim($_POST['GhiChu'] ?? '');

if (empty($address)) {
    send_json_error('Vui lòng chọn hoặc nhập địa chỉ giao hàng.');
}

// Danh sách MaHH cần xóa khỏi giỏ hàng thực tế sau khi đặt hàng
$maHH_to_remove_from_cart = array_column($cart_items, 'MaHH');

$conn->begin_transaction();
try {
    // TẠO ĐƠN HÀNG (DonHang)
    $tongTien = $checkout_cart['total_amount'];
    // Nếu bảng DonHang có cột TenNguoiNhan, SdtNguoiNhan thì thêm vào đây
    $stmt_dh = $conn->prepare("INSERT INTO DonHang (IdTaiKhoan, DiaChiGiao, TongTien, GhiChu) VALUES (?, ?, ?, ?)");
    $stmt_dh->bind_param("isds", $idUser, $address, $tongTien, $note);
    $stmt_dh->execute();
    $maDH = $conn->insert_id;
    if ($maDH <= 0) {
        throw new Exception("Không thể tạo bản ghi đơn hàng.");
    }
    $stmt_dh->close();

    // TẠO CHI TIẾT ĐƠN HÀNG (ChiTietDonHang) và CẬP NHẬT TỒN KHO
    $stmt_ctdh = $conn->prepare("INSERT INTO ChiTietDonHang (MaDH, MaHH, SoLuongSanPham, DonGia) VALUES (?, ?, ?, ?)");
    $stmt_update_stock = $conn->prepare("UPDATE HangHoa SET SoLuongHH = SoLuongHH - ? WHERE MaHH = ? AND SoLuongHH >= ?");

    foreach ($cart_items as $item) {
        // KIỂM TRA TỒN KHO LẦN CUỐI TRƯỚC KHI TRỪ 
        $stmt_check_current_stock = $conn->prepare("SELECT SoLuongHH, TenHH FROM HangHoa WHERE MaHH = ? FOR UPDATE"); // FOR UPDATE để khóa dòng, tránh race condition
        $stmt_check_current_stock->bind_param("i", $item['MaHH']);
        $stmt_check_current_stock->execute();
        $current_stock_result = $stmt_check_current_stock->get_result();
        if (!($current_stock_row = $current_stock_result->fetch_assoc()) || $current_stock_row['SoLuongHH'] < $item['SoLuong']) {
            $tenSPError = $current_stock_row['TenHH'] ?? ('Sản phẩm ID ' . $item['MaHH']);
            throw new Exception("Rất tiếc, sản phẩm '" . htmlspecialchars($tenSPError) . "' không đủ số lượng tồn kho. Chỉ còn " . ($current_stock_row['SoLuongHH'] ?? 0) . ".");
        }
        $stmt_check_current_stock->close();

        // Cập nhật tồn kho (trừ đi số lượng mua)
        $stmt_update_stock->bind_param("iii", $item['SoLuong'], $item['MaHH'], $item['SoLuong']);
        $stmt_update_stock->execute();
        if ($stmt_update_stock->affected_rows === 0) {
            throw new Exception("Không thể cập nhật tồn kho cho sản phẩm '" . htmlspecialchars($item['TenHH']) . "'.");
        }

        // Thêm chi tiết đơn hàng
        $stmt_ctdh->bind_param("iiid", $maDH, $item['MaHH'], $item['SoLuong'], $item['Gia']);
        $stmt_ctdh->execute();
        if ($stmt_ctdh->affected_rows === 0) {
            throw new Exception("Không thể thêm chi tiết đơn hàng cho sản phẩm '" . htmlspecialchars($item['TenHH']) . "'.");
        }
    }
    $stmt_ctdh->close();
    $stmt_update_stock->close();

    //  TẠO GHI NHẬN THANH TOÁN GIẢ LẬP (ThanhToan)
    $stmt_pay = $conn->prepare("INSERT INTO ThanhToan (MaDH, MaThanhToan, SoTien, PhuongThuc, TrangThai) VALUES (?, ?, ?, ?, ?)");
    $maGiaoDich = uniqid('TXN_', true);
    $trangThaiTT = ($payment_method == 'Tiền mặt') ? 'Thành công' : 'Đang xử lý'; // Giả lập thành công nếu COD
    // Chuyển đổi $tongTien sang decimal(10,2) nếu cần
    $soTienTT = $tongTien;
    $stmt_pay->bind_param("isdss", $maDH, $maGiaoDich, $soTienTT, $payment_method, $trangThaiTT);
    $stmt_pay->execute();
    $stmt_pay->close();

    // XÓA CÁC SẢN PHẨM ĐÃ MUA KHỎI GIỎ HÀNG THỰC TẾ 
    $stmt_gh = $conn->prepare("SELECT MaGH FROM GioHang WHERE IdTaiKhoan = ?");
    $stmt_gh->bind_param("i", $idUser);
    $stmt_gh->execute();
    $res_gh = $stmt_gh->get_result();
    if ($row_gh = $res_gh->fetch_assoc()) {
        $maGH = $row_gh['MaGH'];
        if (!empty($maHH_to_remove_from_cart)) {
            $placeholders = implode(',', array_fill(0, count($maHH_to_remove_from_cart), '?'));
            $types = str_repeat('i', count($maHH_to_remove_from_cart));
            $stmt_clear = $conn->prepare("DELETE FROM ChiTietGioHang WHERE MaGH = ? AND MaHH IN ($placeholders)");
            // Bind MaGH trước, sau đó bind các MaHH dùng spread operator (...)
            $stmt_clear->bind_param("i" . $types, $maGH, ...$maHH_to_remove_from_cart);
            $stmt_clear->execute();
            $stmt_clear->close();
        }
    }
    $stmt_gh->close();

    // Xóa giỏ hàng thanh toán khỏi session
    unset($_SESSION['checkout_cart']);

    // Hoàn tất transaction
    $conn->commit();

    // GỬI PHẢN HỒI THÀNH CÔNG (JSON)
    echo json_encode([
        'success' => true,
        'message' => 'Đặt hàng thành công!',
        'MaDH' => $maDH // Gửi kèm MaDH để JavaScript chuyển hướng
    ]);
    exit;
} catch (Exception $exception) { // Bắt lỗi Exception chung
    $conn->rollback(); // Hoàn tác tất cả thay đổi nếu có lỗi
    error_log("Lỗi khi xử lý thanh toán: UserID {$idUser}, Error: " . $exception->getMessage()); // Ghi log chi tiết
    // Gửi phản hồi lỗi JSON cho client
    send_json_error("Đã có lỗi xảy ra khi xử lý đơn hàng: " . $exception->getMessage());
}
