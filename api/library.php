<?php
declare(strict_types=1);

/**
 * GET  api/library.php          — catalogue
 * GET  api/library.php?mine=1   — the signed-in user's loans
 * POST api/library.php          — { action: "borrow", book_id } | { action: "return", loan_id }
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('GET', 'POST');

if (request_method() === 'GET') {
    if (filter_var(query('mine', false), FILTER_VALIDATE_BOOLEAN)) {
        $user = require_auth();

        ok(db()->all(
            'SELECT l.id, l.borrowed_at, l.due_at, l.returned_at, l.status,
                    b.title, b.author, b.isbn, b.category,
                    CASE WHEN l.status = \'active\' AND l.due_at < CURDATE() THEN 1 ELSE 0 END AS is_overdue
               FROM library_loans l
               JOIN library_books b ON b.id = l.book_id
              WHERE l.user_id = ?
              ORDER BY l.borrowed_at DESC',
            [(int) $user['id']]
        ));
    }

    $search = trim((string) query('q', ''));
    $pdo = db();
    $sql = 'SELECT lb.*, d.name AS department_name
              FROM library_books lb
              LEFT JOIN departments d ON d.id = lb.department_id';
    $params = [];

    if ($search !== '') {
        $sql .= ' WHERE lb.title LIKE ? OR lb.author LIKE ? OR lb.isbn LIKE ?';
        $term = '%' . $search . '%';
        $params = [$term, $term, $term];
    }

    $sql .= ' ORDER BY lb.title LIMIT 100';

    ok($pdo->all($sql, $params));
}

$user = require_auth();

$data = validate(request_data(), [
    'action'  => 'required|in:borrow,return',
    'book_id' => 'nullable|integer|min:1',
    'loan_id' => 'nullable|integer|min:1',
]);

if ($data['action'] === 'borrow') {
    if (empty($data['book_id'])) {
        fail('book_id is required to borrow.', 422);
    }

    $loan = db()->transaction(static function (Database $db) use ($user, $data): array {
        $maxBooks = (int) setting('library_max_books', '3');
        $loanDays = (int) setting('library_loan_days', '14');

        $active = (int) $db->value(
            "SELECT COUNT(*) FROM library_loans WHERE user_id = ? AND status = 'active'",
            [(int) $user['id']],
            0
        );

        if ($active >= $maxBooks) {
            throw new HttpException('You already have ' . $active . ' active loans (limit ' . $maxBooks . ').', 409);
        }

        $book = $db->one('SELECT id, title, available_copies FROM library_books WHERE id = ? FOR UPDATE', [(int) $data['book_id']]);

        if ($book === null) {
            throw new HttpException('Book not found.', 404);
        }

        if ((int) $book['available_copies'] < 1) {
            throw new HttpException('No copies of "' . $book['title'] . '" are available right now.', 409);
        }

        $dueDate = date('Y-m-d', strtotime('+' . $loanDays . ' days'));

        $loanId = $db->insert(
            'INSERT INTO library_loans (book_id, user_id, due_at) VALUES (?, ?, ?)',
            [(int) $book['id'], (int) $user['id'], $dueDate]
        );

        $db->exec('UPDATE library_books SET available_copies = available_copies - 1 WHERE id = ?', [(int) $book['id']]);

        notify_user(
            (int) $user['id'],
            'library',
            'Book borrowed',
            '"' . $book['title'] . '" is due on ' . $dueDate . '.',
            'library'
        );

        return ['loan_id' => $loanId, 'title' => $book['title'], 'due_at' => $dueDate];
    });

    audit_log('library.borrow', 'library_loans', (int) $loan['loan_id']);

    ok($loan, 'Borrowed "' . $loan['title'] . '". Due ' . $loan['due_at'] . '.', 201);
}

if (empty($data['loan_id'])) {
    fail('loan_id is required to return a book.', 422);
}

$returned = db()->transaction(static function (Database $db) use ($user, $data): array {
    $loan = $db->one(
        'SELECT l.*, b.title FROM library_loans l JOIN library_books b ON b.id = l.book_id
          WHERE l.id = ? FOR UPDATE',
        [(int) $data['loan_id']]
    );

    if ($loan === null) {
        throw new HttpException('Loan not found.', 404);
    }

    if ((int) $loan['user_id'] !== (int) $user['id'] && $user['role'] === ROLE_STUDENT) {
        throw new HttpException('You can only return your own loans.', 403);
    }

    if ($loan['status'] === 'returned') {
        throw new HttpException('This copy has already been returned.', 409);
    }

    $db->exec("UPDATE library_loans SET status = 'returned', returned_at = NOW() WHERE id = ?", [(int) $loan['id']]);
    $db->exec('UPDATE library_books SET available_copies = available_copies + 1 WHERE id = ?', [(int) $loan['book_id']]);

    return ['loan_id' => (int) $loan['id'], 'title' => $loan['title']];
});

audit_log('library.return', 'library_loans', (int) $returned['loan_id']);

ok($returned, 'Returned "' . $returned['title'] . '".');
