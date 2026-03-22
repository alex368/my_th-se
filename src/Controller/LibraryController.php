<?php

namespace App\Controller;

use App\Entity\Book;
use App\Form\BookType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

final class LibraryController extends AbstractController
{
    // #[Route('/', name: 'app_library')]
    // public function index(): Response
    // {
    //     return $this->render('library/index.html.twig', [
    //         'controller_name' => 'LibraryController',
    //     ]);
    // }
    #[Route('/library/upload', name: 'app_library_upload', methods: ['GET','POST'])]
public function upload(
    Request $request,
    EntityManagerInterface $em,
    SluggerInterface $slugger,
    #[Autowire('%documents_upload_dir%')] string $documentsUploadDir
): Response {
    // dd(...) bloque tout: enlève-le quand tu testes vraiment l’upload
    // dd('TODO: ...');

    $form = $this->createForm(BookType::class);
    $form->handleRequest($request);

    if ($form->isSubmitted() && $form->isValid()) {
        /** @var \Symfony\Component\HttpFoundation\File\UploadedFile|null $file */
        $file = $form->get('file')->getData();
        if (!$file) {
            $this->addFlash('warning', 'Aucun fichier sélectionné.');
            return $this->redirectToRoute('app_library_upload');
        }

$originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
$safeName = $slugger->slug($originalName)->lower();
$ext = $file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin';

$storedName = $safeName.'-'.bin2hex(random_bytes(6)).'.'.$ext;

// ✅ récupérer AVANT move()
$mimeType = (string) $file->getClientMimeType();
$size = (int) $file->getSize();

$file->move($documentsUploadDir, $storedName);

$doc = (new Book())
    ->setOriginalName($file->getClientOriginalName())
    ->setStoredName($storedName)
    ->setMimeType($mimeType)
    ->setSize($size);

$em->persist($doc);
$em->flush();

$this->addFlash('success', 'Document uploadé.');
return $this->redirectToRoute('app_library_list');
    }

    return $this->render('library/add.html.twig', [
        'form' => $form->createView(),
    ]);
    }

    #[Route('/', name: 'app_library_list', methods: ['GET'])]
    public function list(EntityManagerInterface $em): Response
    {
        $docs = $em->getRepository(Book::class)->findBy([], ['id' => 'DESC']);

        return $this->render('library/index.html.twig', [
            'documents' => $docs,
        ]);
    }
}
