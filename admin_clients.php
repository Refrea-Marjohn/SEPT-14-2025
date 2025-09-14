<?php
// AJAX handler for modal content (MUST be before any HTML output)
if (isset($_GET['ajax_client_details']) && isset($_GET['client_id'])) {
    require_once 'config.php';
    session_start();
    $admin_id = $_SESSION['user_id'];
    $cid = intval($_GET['client_id']);
    
    // Get client info
    $stmt = $conn->prepare("SELECT id, name, email, phone_number FROM user_form WHERE id=?");
    $stmt->bind_param("i", $cid);
    $stmt->execute();
    $cinfo = $stmt->get_result()->fetch_assoc();
    
    // Get all cases for this client (either assigned to admin or any attorney)
    $cases = [];
    $stmt = $conn->prepare("SELECT ac.*, a.name as attorney_name 
                          FROM attorney_cases ac 
                          LEFT JOIN user_form a ON ac.attorney_id = a.id 
                          WHERE ac.client_id=? 
                          ORDER BY ac.created_at DESC");
    $stmt->bind_param("i", $cid);
    $stmt->execute();
    $cres = $stmt->get_result();
    while ($row = $cres->fetch_assoc()) $cases[] = $row;
    
    // Get recent messages (last 10) - check admin_messages table for messages to/from admin
    $msgs = [];
    $stmt = $conn->prepare("SELECT message, sent_at, 'client' as sender FROM admin_messages WHERE recipient_id=? AND admin_id=?
        UNION ALL
        SELECT message, sent_at, 'admin' as sender FROM admin_messages WHERE admin_id=? AND recipient_id=?
        ORDER BY sent_at DESC LIMIT 10");
    $stmt->bind_param("iiii", $admin_id, $cid, $admin_id, $cid);
    $stmt->execute();
    $mres = $stmt->get_result();
    while ($row = $mres->fetch_assoc()) $msgs[] = $row;
    ?>
    <div style="margin-bottom:18px;">
        <h2 style="margin-bottom:6px;">Client: <?= htmlspecialchars($cinfo['name']) ?></h2>
        <div><b>Email:</b> <?= htmlspecialchars($cinfo['email']) ?> | <b>Phone:</b> <?= htmlspecialchars($cinfo['phone_number']) ?></div>
    </div>
    <div>
        <h3>Cases</h3>
        <div class="case-list">
            <?php if (count($cases) === 0): ?>
                <div style="color:#888;">No cases for this client.</div>
            <?php else: 
                $active_count = 0;
                $pending_count = 0;
                $closed_count = 0;
                foreach ($cases as $case) {
                    if ($case['status'] === 'Active') $active_count++;
                    elseif ($case['status'] === 'Pending') $pending_count++;
                    elseif ($case['status'] === 'Closed') $closed_count++;
                }
            ?>
                <div class="case-stats" style="margin-bottom: 15px; padding: 10px; background: #f8f9fa; border-radius: 8px;">
                    <div style="display: flex; gap: 20px; justify-content: center;">
                        <div class="stat-item" style="text-align: center;">
                            <div style="font-size: 1.5rem; font-weight: bold; color: #28a745;"><?= $active_count ?></div>
                            <div style="font-size: 0.9rem; color: #666;">Active</div>
                        </div>
                        <div class="stat-item" style="text-align: center;">
                            <div style="font-size: 1.5rem; font-weight: bold; color: #ffc107;"><?= $pending_count ?></div>
                            <div style="font-size: 0.9rem; color: #666;">Pending</div>
                        </div>
                        <div class="stat-item" style="text-align: center;">
                            <div style="font-size: 1.5rem; font-weight: bold; color: #6c757d;"><?= $closed_count ?></div>
                            <div style="font-size: 0.9rem; color: #666;">Closed</div>
                        </div>
                    </div>
                </div>
                <?php foreach ($cases as $case): ?>
                <div class="case-item">
                    <b>#<?= htmlspecialchars($case['id']) ?> - <?= htmlspecialchars($case['title']) ?></b> 
                    <span class="status-badge status-<?= strtolower($case['status']) ?>" style="padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; margin-left: 8px;">
                        <?= htmlspecialchars($case['status']) ?>
                    </span>
                    <div style="font-size:0.97em; color:#666;">
                        Type: <?= htmlspecialchars($case['case_type']) ?> | 
                        Attorney: <?= htmlspecialchars($case['attorney_name'] ?? 'Unassigned') ?> | 
                        Next Hearing: <?= htmlspecialchars($case['next_hearing'] ?? 'N/A') ?>
                    </div>
                </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
    <div class="chat-area">
        <h3 style="margin-bottom:8px;">Recent Messages</h3>
        <?php if (count($msgs) === 0): ?>
            <div style="color:#888;">No messages yet.</div>
        <?php else: foreach (array_reverse($msgs) as $m): ?>
            <div class="chat-bubble <?= $m['sender'] === 'admin' ? 'sent' : 'received' ?>">
                <b><?= $m['sender'] === 'admin' ? 'You' : 'Client' ?>:</b> <?= htmlspecialchars($m['message']) ?>
                <div class="chat-meta">Sent at: <?= htmlspecialchars($m['sent_at']) ?></div>
            </div>
        <?php endforeach; endif; ?>
    </div>
    <?php
    exit();
}

require_once 'session_manager.php';
validateUserAccess('admin');

require_once 'config.php';
require_once 'audit_logger.php';
require_once 'action_logger_helper.php';
$admin_id = $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT profile_image FROM user_form WHERE id=?");
$stmt->bind_param("i", $admin_id);
$stmt->execute();
$res = $stmt->get_result();
$profile_image = '';
if ($res && $row = $res->fetch_assoc()) {
    $profile_image = $row['profile_image'];
}
if (!$profile_image || !file_exists($profile_image)) {
        $profile_image = 'images/default-avatar.jpg';
    }

// Fetch only clients assigned to this admin
$clients = [];
$stmt = $conn->prepare("SELECT DISTINCT uf.id, uf.name, uf.email, uf.phone_number 
                        FROM user_form uf 
                        INNER JOIN attorney_cases ac ON uf.id = ac.client_id 
                        WHERE uf.user_type='client' AND ac.attorney_id = ? 
                        ORDER BY uf.name");
$stmt->bind_param("i", $admin_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) $clients[] = $row;

// Total clients
$total_clients = count($clients);

// Total active cases in the system
$stmt = $conn->prepare("SELECT COUNT(*) FROM attorney_cases WHERE status='Active'");
$stmt->execute();
$active_cases = $stmt->get_result()->fetch_row()[0];

// Unread messages for admin (from all clients)
$stmt = $conn->prepare("SELECT COUNT(*) FROM admin_messages WHERE recipient_id=?");
$stmt->bind_param("i", $admin_id);
$stmt->execute();
$unread_messages = $stmt->get_result()->fetch_row()[0];

// Total cases in the system
$stmt = $conn->prepare("SELECT COUNT(*) FROM attorney_cases");
$stmt->execute();
$total_cases = $stmt->get_result()->fetch_row()[0];

// For each client, get their active cases count and last contact
$client_details = [];
foreach ($clients as $c) {
    $cid = $c['id'];
    
    $stmt = $conn->prepare("SELECT COUNT(*) FROM attorney_cases WHERE client_id=? AND status='Active'");
    $stmt->bind_param("i", $cid);
    $stmt->execute();
    $active = $stmt->get_result()->fetch_row()[0];
    
    $stmt = $conn->prepare("SELECT COUNT(*) FROM attorney_cases WHERE client_id=?");
    $stmt->bind_param("i", $cid);
    $stmt->execute();
    $total_client_cases = $stmt->get_result()->fetch_row()[0];
    
    $stmt = $conn->prepare("SELECT sent_at FROM (
        SELECT sent_at FROM admin_messages WHERE recipient_id=? AND admin_id=?
        UNION ALL
        SELECT sent_at FROM admin_messages WHERE admin_id=? AND recipient_id=?
        ORDER BY sent_at DESC LIMIT 1
    ) as t ORDER BY sent_at DESC LIMIT 1");
    $stmt->bind_param("iiii", $admin_id, $cid, $admin_id, $cid);
    $stmt->execute();
    $last_msg = $stmt->get_result()->fetch_row()[0] ?? '-';
    
    $status = $active > 0 ? 'Active' : 'Inactive';
    $client_details[] = [
        'id' => $cid,
        'name' => $c['name'],
        'email' => $c['email'],
        'phone' => $c['phone_number'],
        'active_cases' => $active,
        'total_cases' => $total_client_cases,
        'last_contact' => $last_msg,
        'status' => $status
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Client Management - Admin Dashboard</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/dashboard.css">
    <style>
        /* Enhanced Client Management Styles - Maroon Theme */
        .client-header {
            background: linear-gradient(135deg, #8B1538 0%, #5D0E26 100%);
            color: white;
            padding: 2rem;
            border-radius: 16px;
            margin-bottom: 2rem;
            position: relative;
            overflow: hidden;
        }

        .client-header::before {
            content: '';
            position: absolute;
            top: 0;
            right: 0;
            width: 200px;
            height: 200px;
            background: rgba(255, 255, 255, 0.1);
            border-radius: 50%;
            transform: translate(50%, -50%);
        }

        .client-header h1 {
            margin: 0 0 0.5rem 0;
            font-size: 2.5rem;
            font-weight: 700;
        }

        .client-header p {
            margin: 0;
            font-size: 1.1rem;
            opacity: 0.9;
        }

        .quick-actions {
            display: flex;
            gap: 1rem;
            margin: 2rem 0;
            flex-wrap: wrap;
        }

        .quick-actions .btn {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.75rem 1.5rem;
            border-radius: 12px;
            font-weight: 500;
            transition: all 0.3s ease;
            text-decoration: none;
        }

        .quick-actions .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.15);
        }

        .client-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        
        @media (max-width: 1200px) {
            .client-grid {
                grid-template-columns: repeat(3, 1fr);
            }
        }
        
        @media (max-width: 900px) {
            .client-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }
        
        @media (max-width: 600px) {
            .client-grid {
                grid-template-columns: 1fr;
            }
        }

        .client-card {
            background: white;
            border-radius: 16px;
            padding: 1.5rem;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
            transition: all 0.3s ease;
            border: 1px solid #f0f0f0;
            cursor: pointer;
        }

        .client-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 40px rgba(0, 0, 0, 0.15);
            border-color: #1976d2;
        }

        .client-card-header {
            display: flex;
            align-items: center;
            gap: 1rem;
            margin-bottom: 1rem;
        }

        .client-avatar {
            width: 60px;
            height: 60px;
            border-radius: 50%;
            overflow: hidden;
            flex-shrink: 0;
        }

        .avatar-placeholder {
            width: 100%;
            height: 100%;
            background: linear-gradient(135deg, #8B1538 0%, #5D0E26 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 1.5rem;
        }

        .client-info h3 {
            margin: 0 0 0.25rem 0;
            color: #8B1538;
            font-weight: 600;
        }

        .client-info p {
            margin: 0;
            color: #666;
            font-size: 0.9rem;
        }

        .client-stats {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 0.75rem;
            margin-bottom: 1rem;
        }

        .stat-item {
            text-align: center;
            padding: 0.75rem;
            background: #f8f9fa;
            border-radius: 8px;
            border: 1px solid #e9ecef;
        }

        .stat-item.active {
            background: rgba(39, 174, 96, 0.1);
            border-color: rgba(39, 174, 96, 0.2);
        }

        .stat-item.pending {
            background: rgba(243, 156, 18, 0.1);
            border-color: rgba(243, 156, 18, 0.2);
        }

        .stat-item.closed {
            background: rgba(108, 117, 125, 0.1);
            border-color: rgba(108, 117, 125, 0.2);
        }

        .stat-number {
            font-size: 1.5rem;
            font-weight: 700;
            color: #1976d2;
            margin-bottom: 0.25rem;
        }

        .stat-label {
            font-size: 0.8rem;
            color: #666;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .client-actions {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
            align-items: center;
        }

        .btn-sm {
            padding: 0.5rem 1rem;
            font-size: 0.85rem;
        }

        .client-status {
            display: inline-block;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .status-active {
            background: rgba(39, 174, 96, 0.1);
            color: #2e7d32;
            border: 1px solid rgba(39, 174, 96, 0.3);
        }

        .status-inactive {
            background: rgba(244, 67, 54, 0.1);
            color: #c62828;
            border: 1px solid rgba(244, 67, 54, 0.3);
        }

        /* Button Styles */
        .btn {
            border: none;
            border-radius: 8px;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }

        .btn-primary {
            background: #8B1538;
            color: white;
        }

        .btn-primary:hover {
            background: #5D0E26;
        }

        .btn-secondary {
            background: #6c757d;
            color: white;
        }

        .btn-secondary:hover {
            background: #5a6268;
        }
        .modal-bg { display:none; position:fixed; top:0; left:0; width:100vw; height:100vh; background:rgba(0,0,0,0.3); z-index: 9999; }
        .modal-content {
            background:#fff;
            border-radius:10px;
            max-width:600px;
            margin:60px auto;
            padding:32px;
            position:relative;
            max-height:80vh;
            overflow-y:auto;
            word-wrap:break-word;
        }
        .close-modal { position:absolute; top:16px; right:20px; font-size:1.5em; cursor:pointer; color:#888; }
        .case-list { margin-top:18px; }
        .case-item { background:#f8f9fa; border-radius:8px; padding:10px 16px; margin-bottom:10px; }
        .section-divider { border-bottom:1px solid #e0e0e0; margin:24px 0 16px 0; }
        .chat-area { margin-top:28px; }
        .chat-bubble { 
            margin-bottom:10px; 
            padding:10px 14px; 
            border-radius:8px; 
            background:#f3f7fa; 
            display:inline-block; 
            word-break:break-word; 
            max-width:80%; 
        }
        .chat-bubble.sent { 
            background:#e3f0ff; 
            margin-left:auto; 
            display:block; 
        }
        .chat-bubble.received { 
            background:#f0f0f0; 
            margin-right:auto; 
            display:block; 
        }
        .chat-meta { 
            font-size:0.8em; 
            color:#666; 
            margin-top:5px; 
        }
        .section-title { font-size:1.2em; font-weight:600; margin-bottom:10px; margin-top:18px; }
        .status-badge {
            padding: 4px 8px;
            border-radius: 12px;
            font-size: 0.8em;
            font-weight: 500;
        }
        .status-active { background: #d4edda; color: #155724; }
        .status-pending { background: #fff3cd; color: #856404; }
        .status-closed { background: #d1ecf1; color: #0c5460; }
        .status-inactive { background: #f8d7da; color: #721c24; }
    </style>
</head>
<body>
     <!-- Sidebar -->
     <div class="sidebar">
                <div class="sidebar-header">
            <img src="images/logo.jpg" alt="Logo">
            <h2>Opiña Law Office</h2>
        </div>
        <ul class="sidebar-menu">
            <li><a href="admin_dashboard.php"><i class="fas fa-home"></i><span>Dashboard</span></a></li>
            <li><a href="admin_documents.php"><i class="fas fa-file-alt"></i><span>Document Storage</span></a></li>
            <li><a href="admin_document_generation.php"><i class="fas fa-file-alt"></i><span>Document Generations</span></a></li>
            <li><a href="admin_schedule.php"><i class="fas fa-calendar-alt"></i><span>Schedule</span></a></li>
            <li><a href="admin_usermanagement.php"><i class="fas fa-users-cog"></i><span>User Management</span></a></li>
            <li><a href="admin_managecases.php"><i class="fas fa-gavel"></i><span>Case Management</span></a></li>
            <li><a href="admin_clients.php" class="active"><i class="fas fa-users"></i><span>My Clients</span></a></li>
            <li><a href="admin_messages.php"><i class="fas fa-comments"></i><span>Messages</span></a></li>
            <li><a href="admin_audit.php"><i class="fas fa-history"></i><span>Audit Trail</span></a></li>
        </ul>
    </div>
    <div class="main-content">
        <div class="header">
            <div class="header-title">
                <h1>Client Management</h1>
                <p>Manage all clients in the system and view their cases</p>
            </div>
            <div class="user-info">
                <img src="<?= htmlspecialchars($profile_image) ?>" alt="Admin" style="object-fit:cover;width:60px;height:60px;border-radius:50%;border:2px solid #1976d2;">
                <div class="user-details">
                    <h3><?php echo $_SESSION['user_name']; ?></h3>
                    <p>Administrator</p>
                </div>
            </div>
        </div>
        <div class="dashboard-cards">
            <div class="card">
                <div class="card-icon"><i class="fas fa-users"></i></div>
                <div class="card-info"><h3>Total Clients</h3><p><?= $total_clients ?></p></div>
            </div>
            <div class="card">
                <div class="card-icon"><i class="fas fa-gavel"></i></div>
                <div class="card-info"><h3>Active Cases</h3><p><?= $active_cases ?></p></div>
            </div>
            <div class="card">
                <div class="card-icon"><i class="fas fa-envelope"></i></div>
                <div class="card-info"><h3>Unread Messages</h3><p><?= $unread_messages ?></p></div>
            </div>
            <div class="card">
                <div class="card-icon"><i class="fas fa-folder"></i></div>
                <div class="card-info"><h3>Total Cases</h3><p><?= $total_cases ?></p></div>
            </div>
        </div>


        <!-- Quick Actions -->
        <div class="quick-actions">
            <button onclick="openAddClientModal()" class="btn btn-primary">
                <i class="fas fa-user-plus"></i>
                Add New Client
            </button>
            <a href="admin_managecases.php" class="btn btn-secondary">
                <i class="fas fa-plus"></i>
                New Case
            </a>
            <a href="admin_messages.php" class="btn btn-secondary">
                <i class="fas fa-envelope"></i>
                Send Message
            </a>
            <a href="admin_schedule.php" class="btn btn-secondary">
                <i class="fas fa-calendar"></i>
                Schedule Meeting
            </a>
            <button class="btn btn-secondary" onclick="refreshClientData()">
                <i class="fas fa-sync-alt"></i>
                Refresh Data
            </button>
        </div>

        <!-- Client Grid -->
        <div class="client-grid">
            <?php if (count($client_details) === 0): ?>
                <div style="grid-column: 1 / -1; text-align: center; padding: 3rem; color: #666;">
                    <i class="fas fa-users" style="font-size: 4rem; margin-bottom: 1rem; opacity: 0.3;"></i>
                    <h3>No Clients Yet</h3>
                    <p>No clients found in the system. Start by adding new clients.</p>
                </div>
            <?php else: ?>
                <?php foreach ($client_details as $c): ?>
                <div class="client-card" data-client-id="<?= $c['id'] ?>" data-client-name="<?= htmlspecialchars($c['name']) ?>" data-attorney-id="<?= $c['attorney_id'] ?? '' ?>">
                    <div class="client-card-header">
                        <div class="client-avatar">
                            <div class="avatar-placeholder">
                                <i class="fas fa-user"></i>
                            </div>
                        </div>
                        <div class="client-info">
                            <h3><?= htmlspecialchars($c['name']) ?></h3>
                            <p><i class="fas fa-envelope"></i> <?= htmlspecialchars($c['email']) ?></p>
                        </div>
                    </div>

                    <div class="client-stats">
                        <div class="stat-item active">
                            <div class="stat-number"><?= $c['active_cases'] ?></div>
                            <div class="stat-label">Active</div>
                        </div>
                        <div class="stat-item pending">
                            <div class="stat-number"><?= $c['pending_cases'] ?? 0 ?></div>
                            <div class="stat-label">Pending</div>
                        </div>
                        <div class="stat-item closed">
                            <div class="stat-number"><?= $c['closed_cases'] ?? ($c['total_cases'] - $c['active_cases']) ?></div>
                            <div class="stat-label">Closed</div>
                        </div>
                    </div>

                    <div class="client-actions">
                        <button class="btn btn-primary btn-sm" onclick="viewClientDetails(<?= $c['id'] ?>, '<?= htmlspecialchars($c['name']) ?>')">
                            <i class="fas fa-eye"></i> View Details
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <!-- Add Client Modal -->
    <div id="addClientModal" style="display: none; position: fixed; z-index: 9999; left: 0; top: 0; width: 100%; height: 100%; background: linear-gradient(135deg, rgba(93, 14, 38, 0.8), rgba(139, 21, 56, 0.6)); backdrop-filter: blur(8px); align-items: center; justify-content: center;">
        <div style="background: linear-gradient(145deg, #ffffff 0%, #f8fafc 100%); border-radius: 24px; width: 90%; max-width: 800px; height: 85vh; position: relative; box-shadow: 0 25px 80px rgba(93, 14, 38, 0.3), 0 0 0 1px rgba(255,255,255,0.1); border: 1px solid rgba(93, 14, 38, 0.1); overflow: hidden; display: flex; flex-direction: column;">
            
            <!-- Modal Header -->
            <div style="background: linear-gradient(135deg, #5D0E26 0%, #8B1538 100%); padding: 20px 32px;">
                <div style="display: flex; align-items: center; justify-content: space-between;">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        <div style="width: 40px; height: 40px; background: rgba(255,255,255,0.2); border-radius: 8px; display: flex; align-items: center; justify-content: center;">
                            <i class="fas fa-user-plus" style="color: white; font-size: 16px;"></i>
                        </div>
                        <div>
                            <h2 style="color: white; margin: 0; font-size: 1.4em; font-weight: 700;">Add New Client</h2>
                            <p style="color: rgba(255,255,255,0.9); margin: 2px 0 0 0; font-size: 0.85em;">Create client account for walk-in clients</p>
                        </div>
                    </div>
                    <button onclick="closeAddClientModal()" style="width: 36px; height: 36px; background: rgba(255,255,255,0.2); border: none; border-radius: 8px; color: white; font-size: 16px; cursor: pointer; transition: all 0.3s ease; display: flex; align-items: center; justify-content: center;" onmouseover="this.style.background='rgba(255,255,255,0.3)'" onmouseout="this.style.background='rgba(255,255,255,0.2)'">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
            </div>
            
            <!-- Modal Content -->
            <div style="flex: 1; padding: 24px; display: flex; flex-direction: column; overflow-y: auto;">
            
            <form id="addClientForm" style="display: flex; flex-direction: column;">
                <!-- Error Message Display -->
                <div id="errorMessage" style="display: none; background: linear-gradient(135deg, #fef2f2 0%, #fecaca 100%); color: #dc2626; border: 1px solid #fca5a5; padding: 12px; border-radius: 8px; margin-bottom: 16px; font-weight: 500; font-size: 0.9em;">
                    <i class="fas fa-exclamation-circle" style="margin-right: 6px;"></i>
                    <span id="errorText"></span>
                </div>
                
                <!-- Form Fields Container - 3 Column Layout -->
                <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 16px; margin-bottom: 20px;">
                    <!-- Column 1 -->
                    <div style="display: flex; flex-direction: column; gap: 16px;">
                        <div>
                            <label style="display: block; margin-bottom: 6px; font-weight: 600; color: #374151; font-size: 0.8em; text-transform: uppercase; letter-spacing: 0.5px;">Full Name</label>
                            <input type="text" name="name" required style="width: 100%; padding: 10px 12px; border: 2px solid #e5e7eb; border-radius: 8px; font-size: 13px; transition: all 0.3s ease; background: white;" placeholder="Enter full name" onfocus="this.style.borderColor='#5D0E26'" onblur="this.style.borderColor='#e5e7eb'">
                        </div>
                        
                        <div>
                            <label style="display: block; margin-bottom: 6px; font-weight: 600; color: #374151; font-size: 0.8em; text-transform: uppercase; letter-spacing: 0.5px;">Phone Number</label>
                            <input type="text" name="phone_number" id="phoneNumber" maxlength="11" pattern="[0-9]{11}" required style="width: 100%; padding: 10px 12px; border: 2px solid #e5e7eb; border-radius: 8px; font-size: 13px; transition: all 0.3s ease; background: white;" placeholder="Enter phone number (09xxxxxxxxx)" oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 11); validatePhoneNumber();" onkeypress="return event.charCode >= 48 && event.charCode <= 57" onfocus="this.style.borderColor='#5D0E26'" onblur="validatePhoneNumber();">
                        </div>
                        
                        <div>
                            <label style="display: block; margin-bottom: 6px; font-weight: 600; color: #374151; font-size: 0.8em; text-transform: uppercase; letter-spacing: 0.5px;">Password</label>
                            <div style="position: relative;">
                                <input type="password" name="password" id="password" required style="width: 100%; padding: 10px 35px 10px 12px; border: 2px solid #e5e7eb; border-radius: 8px; font-size: 13px; transition: all 0.3s ease; background: white;" placeholder="Enter password" onfocus="this.style.borderColor='#5D0E26'" onblur="this.style.borderColor='#e5e7eb'" oninput="this.value = this.value.replace(/\s/g, ''); checkPasswordStrength()">
                                <i class="fas fa-eye" id="togglePassword" onclick="togglePasswordVisibility('password', 'togglePassword')" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); color: #6b7280; cursor: pointer; font-size: 12px; padding: 4px;" onmouseover="this.style.color='#374151'" onmouseout="this.style.color='#6b7280'"></i>
                            </div>
                            
                            <!-- Password Strength Indicator -->
                            <div id="passwordStrengthIndicator" style="display: none; margin-top: 8px; padding: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px;">
                                <!-- Password Strength Bar -->
                                <div style="margin-bottom: 12px;">
                                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                                        <span style="font-size: 11px; font-weight: 600; color: #64748b;">Password Strength:</span>
                                        <span id="strengthText" style="font-size: 11px; font-weight: 600; color: #64748b;">Weak</span>
                                    </div>
                                    <div style="width: 100%; height: 4px; background: #e2e8f0; border-radius: 2px; overflow: hidden;">
                                        <div id="strengthBar" style="width: 0%; height: 100%; background: #ef4444; transition: all 0.3s ease; border-radius: 2px;"></div>
                                    </div>
                                </div>
                                
                                <!-- Password Requirements Checklist -->
                                <div style="font-size: 11px;">
                                    <div style="margin-bottom: 4px;">
                                        <span id="lengthCheck" style="color: #ef4444;">✗</span>
                                        <span style="margin-left: 6px; color: #64748b;">At least 8 characters</span>
                                    </div>
                                    <div style="margin-bottom: 4px;">
                                        <span id="uppercaseCheck" style="color: #ef4444;">✗</span>
                                        <span style="margin-left: 6px; color: #64748b;">Uppercase letter</span>
                                    </div>
                                    <div style="margin-bottom: 4px;">
                                        <span id="lowercaseCheck" style="color: #ef4444;">✗</span>
                                        <span style="margin-left: 6px; color: #64748b;">Lowercase letter</span>
                                    </div>
                                    <div style="margin-bottom: 4px;">
                                        <span id="numberCheck" style="color: #ef4444;">✗</span>
                                        <span style="margin-left: 6px; color: #64748b;">Number</span>
                                    </div>
                                    <div>
                                        <span id="specialCheck" style="color: #ef4444;">✗</span>
                                        <span style="margin-left: 6px; color: #64748b;">Special char (!@#$%^&*()-_+={}[]:";'<>.,?/\|~)</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Column 2 -->
                    <div style="display: flex; flex-direction: column; gap: 16px;">
                        <div>
                            <label style="display: block; margin-bottom: 6px; font-weight: 600; color: #374151; font-size: 0.8em; text-transform: uppercase; letter-spacing: 0.5px;">Email Address</label>
                            <input type="email" name="email" id="email" required style="width: 100%; padding: 10px 12px; border: 2px solid #e5e7eb; border-radius: 8px; font-size: 13px; transition: all 0.3s ease; background: white;" placeholder="Enter email address" onfocus="this.style.borderColor='#5D0E26'" onblur="this.style.borderColor='#e5e7eb'" oninput="this.value = this.value.replace(/\s/g, '')">
                        </div>
                        
                        <div>
                            <label style="display: block; margin-bottom: 6px; font-weight: 600; color: #374151; font-size: 0.8em; text-transform: uppercase; letter-spacing: 0.5px;">Confirm Phone</label>
                            <input type="text" name="confirm_phone_number" id="confirmPhoneNumber" maxlength="11" pattern="[0-9]{11}" required style="width: 100%; padding: 10px 12px; border: 2px solid #e5e7eb; border-radius: 8px; font-size: 13px; transition: all 0.3s ease; background: white;" placeholder="Confirm phone number" oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 11)" onkeypress="return event.charCode >= 48 && event.charCode <= 57" onfocus="this.style.borderColor='#5D0E26'" onblur="this.style.borderColor='#e5e7eb'">
                        </div>
                        
                        <div>
                            <label style="display: block; margin-bottom: 6px; font-weight: 600; color: #374151; font-size: 0.8em; text-transform: uppercase; letter-spacing: 0.5px;">Confirm Password</label>
                            <div style="position: relative;">
                                <input type="password" name="confirm_password" id="confirm_password" required style="width: 100%; padding: 10px 35px 10px 12px; border: 2px solid #e5e7eb; border-radius: 8px; font-size: 13px; transition: all 0.3s ease; background: white;" placeholder="Confirm password" onfocus="this.style.borderColor='#5D0E26'" onblur="this.style.borderColor='#e5e7eb'" oninput="this.value = this.value.replace(/\s/g, '')">
                                <i class="fas fa-eye" id="toggleConfirmPassword" onclick="togglePasswordVisibility('confirm_password', 'toggleConfirmPassword')" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); color: #6b7280; cursor: pointer; font-size: 12px; padding: 4px;" onmouseover="this.style.color='#374151'" onmouseout="this.style.color='#6b7280'"></i>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Column 3 -->
                    <div style="display: flex; flex-direction: column; gap: 16px;">
                        <div>
                            <label style="display: block; margin-bottom: 6px; font-weight: 600; color: #374151; font-size: 0.8em; text-transform: uppercase; letter-spacing: 0.5px;">Confirm Email</label>
                            <input type="email" name="confirm_email" id="confirm_email" required style="width: 100%; padding: 10px 12px; border: 2px solid #e5e7eb; border-radius: 8px; font-size: 13px; transition: all 0.3s ease; background: white;" placeholder="Confirm email address" onfocus="this.style.borderColor='#5D0E26'" onblur="this.style.borderColor='#e5e7eb'" oninput="this.value = this.value.replace(/\s/g, '')">
                        </div>
                        
                        <!-- Empty space for alignment (no User Type field for clients) -->
                        <div></div>
                        <div></div>
                    </div>
                </div>
                
                <!-- Action Buttons -->
                <div style="display: flex; gap: 12px; justify-content: flex-end; margin-top: auto; padding-top: 16px; border-top: 1px solid #e5e7eb;">
                    <button type="button" onclick="closeAddClientModal()" style="padding: 10px 20px; border: 2px solid #e5e7eb; background: white; border-radius: 8px; cursor: pointer; font-weight: 600; color: #374151; transition: all 0.3s ease; font-size: 13px;" onmouseover="this.style.borderColor='#d1d5db'; this.style.background='#f9fafb'" onmouseout="this.style.borderColor='#e5e7eb'; this.style.background='white'">Cancel</button>
                    <button type="submit" style="padding: 10px 20px; background: linear-gradient(135deg, #5D0E26, #8B1538); color: white; border: none; border-radius: 8px; cursor: pointer; font-weight: 600; transition: all 0.3s ease; font-size: 13px;" onmouseover="this.style.background='linear-gradient(135deg, #8B1538, #5D0E26)'" onmouseout="this.style.background='linear-gradient(135deg, #5D0E26, #8B1538)'">Add Client</button>
                </div>
            </form>
            </div>
        </div>
    </div>

    <!-- Client Details Modal -->
    <div class="modal-bg" id="clientModalBg" style="z-index: 9999 !important;">
        <div class="modal-content" id="client-modal-content" style="z-index: 9999 !important;" style="z-index: 10000 !important;">
            <span class="close-modal" onclick="closeClientModal()">&times;</span>
            <div id="clientModalBody">
                <!-- AJAX content here -->
            </div>
        </div>
    </div>
    <script>
    // Add Client Modal Functions
    function openAddClientModal() {
        document.getElementById('addClientModal').style.display = 'flex';
    }
    
    function closeAddClientModal() {
        document.getElementById('addClientModal').style.display = 'none';
        hideError(); // Clear any error messages
        
        // Hide password strength indicator
        const indicator = document.getElementById('passwordStrengthIndicator');
        if (indicator) {
            indicator.style.display = 'none';
        }
        
        // Reset form
        document.getElementById('addClientForm').reset();
    }
    
    function validatePhoneNumber() {
        const phoneNumber = document.getElementById('phoneNumber').value;
        const phoneInput = document.getElementById('phoneNumber');
        
        if (phoneNumber.length > 0 && phoneNumber.length < 11) {
            if (!phoneNumber.startsWith('09')) {
                phoneInput.style.borderColor = '#dc2626';
                phoneInput.style.backgroundColor = '#fef2f2';
            } else {
                phoneInput.style.borderColor = '#10b981';
                phoneInput.style.backgroundColor = '#f0fdf4';
            }
        } else if (phoneNumber.length === 11) {
            if (phoneNumber.startsWith('09')) {
                phoneInput.style.borderColor = '#10b981';
                phoneInput.style.backgroundColor = '#f0fdf4';
            } else {
                phoneInput.style.borderColor = '#dc2626';
                phoneInput.style.backgroundColor = '#fef2f2';
            }
        } else {
            phoneInput.style.borderColor = '#e5e7eb';
            phoneInput.style.backgroundColor = 'white';
        }
    }
    
    function validateForm() {
            const name = document.querySelector('input[name="name"]').value.trim();
            const email = document.querySelector('input[name="email"]').value.trim();
            const confirmEmail = document.querySelector('input[name="confirm_email"]').value.trim();
            const phoneNumber = document.querySelector('input[name="phone_number"]').value.trim();
            const confirmPhoneNumber = document.querySelector('input[name="confirm_phone_number"]').value.trim();
            const password = document.querySelector('input[name="password"]').value.trim();
            const confirmPassword = document.querySelector('input[name="confirm_password"]').value.trim();
            
            // Clear previous error
            hideError();
            
            // Name validation - allow spaces for full names
            
            if (email.includes(' ')) {
                showError('Email cannot contain spaces!');
                return false;
            }
            
            if (confirmEmail.includes(' ')) {
                showError('Confirm email cannot contain spaces!');
                return false;
            }
            
            if (password.includes(' ')) {
                showError('Password cannot contain spaces!');
                return false;
            }
            
            if (confirmPassword.includes(' ')) {
                showError('Confirm password cannot contain spaces!');
                return false;
            }
            
            // Email validation
            if (email !== confirmEmail) {
                showError('Email addresses do not match!');
                return false;
            }
            
            // Phone validation
            if (phoneNumber !== confirmPhoneNumber) {
                showError('Phone numbers do not match!');
                return false;
            }
            
            // Password validation
            if (password !== confirmPassword) {
                showError('Passwords do not match!');
                return false;
            }
            
            // Enhanced password validation to match server-side requirements
            if (password.length < 8) {
                showError('Password must be at least 8 characters long!');
                return false;
            }
            
            // Check for uppercase, lowercase, number, and special character
            const hasUpperCase = /[A-Z]/.test(password);
            const hasLowerCase = /[a-z]/.test(password);
            const hasNumbers = /\d/.test(password);
            const hasSpecialChar = /[!@#$%^&*()\-_+={}[\]:";'<>.,?/\\|~]/.test(password);
            
            if (!hasUpperCase || !hasLowerCase || !hasNumbers || !hasSpecialChar) {
                showError('Password must include:\n• Uppercase and lowercase letters\n• At least one number\n• At least one special character (!@#$%^&*()...etc)');
                return false;
            }
            
            // Phone number validation
            if (phoneNumber.length !== 11) {
                showError('Phone number must be exactly 11 digits!');
                return false;
            }
            
            if (!/^[0-9]{11}$/.test(phoneNumber)) {
                showError('Phone number must contain only digits!');
                return false;
            }
            
            return true;
        }
        
        // Handle form submission with AJAX
        document.getElementById('addClientForm').addEventListener('submit', function(e) {
            e.preventDefault();
            
            // Validate form first
            if (!validateForm()) {
                return false;
            }
            
            // Show loading state
            const submitBtn = this.querySelector('button[type="submit"]');
            const originalText = submitBtn.textContent;
            submitBtn.textContent = 'Adding Client...';
            submitBtn.disabled = true;
            
            // Get form data
            const formData = new FormData(this);
            
            // Submit via AJAX
            fetch('add_client.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Success - show success message
                    alert('✅ Client successfully registered! Email sent to ' + data.email);
                    // Close modal and reload page
                    closeAddClientModal();
                    // Reload the page to show the new client
                    window.location.reload();
                } else {
                    // Error - show error message
                    showError(data.message || 'Failed to add client. Please try again.');
                    submitBtn.textContent = originalText;
                    submitBtn.disabled = false;
                }
            })
            .catch(error => {
                console.error('Error:', error);
                showError('An error occurred. Please try again.');
                submitBtn.textContent = originalText;
                submitBtn.disabled = false;
            });
        });
        
        function showError(message) {
            const errorDiv = document.getElementById('errorMessage');
            const errorText = document.getElementById('errorText');
            errorText.textContent = message;
            errorDiv.style.display = 'block';
            
            // Scroll to error message
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        
        function hideError() {
            const errorDiv = document.getElementById('errorMessage');
            errorDiv.style.display = 'none';
        }
        
        // Password Strength Checker Function
        function checkPasswordStrength() {
            const password = document.getElementById('password').value;
            const indicator = document.getElementById('passwordStrengthIndicator');
            const strengthBar = document.getElementById('strengthBar');
            const strengthText = document.getElementById('strengthText');
            
            // Show/hide indicator based on password input
            if (password.length > 0) {
                indicator.style.display = 'block';
            } else {
                indicator.style.display = 'none';
                return;
            }
            
            // Check individual requirements
            const hasLength = password.length >= 8;
            const hasUppercase = /[A-Z]/.test(password);
            const hasLowercase = /[a-z]/.test(password);
            const hasNumber = /\d/.test(password);
            const hasSpecial = /[!@#$%^&*()\-_+={}[\]:";'<>.,?/\\|~]/.test(password);
            
            // Update checkmarks
            updateCheckmark('lengthCheck', hasLength);
            updateCheckmark('uppercaseCheck', hasUppercase);
            updateCheckmark('lowercaseCheck', hasLowercase);
            updateCheckmark('numberCheck', hasNumber);
            updateCheckmark('specialCheck', hasSpecial);
            
            // Calculate strength score
            let score = 0;
            if (hasLength) score += 1;
            if (hasUppercase) score += 1;
            if (hasLowercase) score += 1;
            if (hasNumber) score += 1;
            if (hasSpecial) score += 1;
            
            // Update strength bar and text
            let strength = 'Weak';
            let color = '#ef4444';
            let width = '20%';
            
            if (score >= 5) {
                strength = 'Strong';
                color = '#10b981';
                width = '100%';
            } else if (score >= 4) {
                strength = 'Good';
                color = '#3b82f6';
                width = '80%';
            } else if (score >= 3) {
                strength = 'Fair';
                color = '#f59e0b';
                width = '60%';
            } else if (score >= 2) {
                strength = 'Weak';
                color = '#ef4444';
                width = '40%';
            } else {
                strength = 'Very Weak';
                color = '#dc2626';
                width = '20%';
            }
            
            strengthBar.style.width = width;
            strengthBar.style.background = color;
            strengthText.textContent = strength;
            strengthText.style.color = color;
        }
        
        function updateCheckmark(elementId, isValid) {
            const element = document.getElementById(elementId);
            if (isValid) {
                element.textContent = '✓';
                element.style.color = '#10b981';
            } else {
                element.textContent = '✗';
                element.style.color = '#ef4444';
            }
        }
        
        // Function to toggle password visibility
        function togglePasswordVisibility(inputId, toggleIconId) {
            const input = document.getElementById(inputId);
            const icon = document.getElementById(toggleIconId);
            if (input.type === 'password') {
                input.type = 'text';
                icon.classList.remove('fa-eye');
                icon.classList.add('fa-eye-slash');
            } else {
                input.type = 'password';
                icon.classList.remove('fa-eye-slash');
                icon.classList.add('fa-eye');
            }
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const addModal = document.getElementById('addClientModal');
            if (event.target === addModal) {
                closeAddClientModal();
            }
        }

    function closeClientModal() {
        document.getElementById('clientModalBg').style.display = 'none';
        document.getElementById('clientModalBody').innerHTML = '';
    }
    
    function viewClientDetails(clientId, clientName) {
        fetch('admin_clients.php?ajax_client_details=1&client_id=' + clientId)
            .then(r => r.text())
            .then(html => {
                document.getElementById('clientModalBody').innerHTML = html;
                document.getElementById('clientModalBg').style.display = 'block';
                document.body.style.overflow = 'hidden';
            });
    }

    function refreshClientData() {
        location.reload();
    }
    
    // Close modal when clicking outside
    window.onclick = function(event) {
        if (event.target.classList.contains('modal-bg')) {
            closeClientModal();
        }
    }
    </script>
</body>
</html>
