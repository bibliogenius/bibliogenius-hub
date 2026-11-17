<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\CoverTakedownService;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Back office page for a rights holder's cover takedown request: paste the
 * ISBN or the image URL from the request, check the thumbnail, remove.
 * The console command `app:cover-block` does the same through the same
 * service, for the cases the page cannot reach.
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute('/cover-takedown', name: 'cover_takedown')]
class CoverTakedownController extends AbstractController
{
    private const CSRF_ID = 'cover-takedown';

    public function __construct(
        private readonly CoverTakedownService $takedowns,
    ) {}

    #[AdminRoute('/', name: 'index', options: ['methods' => ['GET']])]
    public function index(Request $request): Response
    {
        $query = trim((string) $request->query->get('q', ''));

        return $this->render('admin/cover_takedown.html.twig', [
            'query' => $query,
            'result' => $query !== '' ? $this->takedowns->search($query) : null,
            'blocks' => $this->takedowns->blocks(),
            'csrf_id' => self::CSRF_ID,
        ]);
    }

    #[AdminRoute('/block', name: 'block', options: ['methods' => ['POST']])]
    public function block(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->backToSearch($request);
        }

        $nodeId = (string) $request->request->get('node_id');
        $bookId = (string) $request->request->get('book_id');
        $reason = (string) $request->request->get('reason');

        try {
            $outcome = $this->takedowns->block($nodeId, $bookId, $reason);
        } catch (\InvalidArgumentException) {
            $this->addFlash('danger', 'Invalid node id or book id.');
            return $this->backToSearch($request);
        }

        $this->addFlash('success', sprintf(
            'Cover %s. %s',
            $outcome['created'] ? 'removed and blocked' : 'was already blocked',
            $outcome['file_deleted'] ? 'The stored file was deleted.' : 'No file was stored.',
        ));

        return $this->backToSearch($request);
    }

    #[AdminRoute('/unblock', name: 'unblock', options: ['methods' => ['POST']])]
    public function unblock(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->backToSearch($request);
        }

        try {
            $removed = $this->takedowns->unblock(
                (string) $request->request->get('node_id'),
                (string) $request->request->get('book_id'),
            );
        } catch (\InvalidArgumentException) {
            $this->addFlash('danger', 'Invalid node id or book id.');
            return $this->backToSearch($request);
        }

        $this->addFlash(
            $removed ? 'success' : 'warning',
            $removed
                ? 'Block lifted. The cover comes back at the owner\'s next upload.'
                : 'This cover was not blocked.',
        );

        return $this->backToSearch($request);
    }

    private function backToSearch(Request $request): Response
    {
        $query = trim((string) $request->request->get('q', ''));

        return $this->redirectToRoute('admin_cover_takedown_index', $query !== '' ? ['q' => $query] : []);
    }
}
