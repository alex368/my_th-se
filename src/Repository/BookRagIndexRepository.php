<?php

namespace App\Repository;

use App\Entity\BookRagIndex;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class BookRagIndexRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BookRagIndex::class);
    }

    // public function findOneByCourseId(int $courseId): ?CourseRagIndex
    // {
    //     return $this->createQueryBuilder('i')
    //         ->where('i.course = :cid')
    //         ->setParameter('cid', $courseId)
    //         ->getQuery()
    //         ->getOneOrNullResult();
    // }
}
