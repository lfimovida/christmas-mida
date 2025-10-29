import { Card, CardContent, CardTitle } from "@/Components/ui/card";
import { TabsContent } from "@/Components/ui/tabs";
import { getAllCommissionGroups } from "@/services/comissions-group/get-all-comission-group";
import { useInfiniteQuery } from "@tanstack/react-query";
import { useState } from "react";
import { FaSpinner } from "react-icons/fa";
import { Button } from "@/Components/ui/button";
import { CardComissionGroup } from "./cardGroup";
import { FileX, X, Loader2 } from "lucide-react";
import { Skeleton } from "@/Components/ui/skeleton";

export function TabContentGroup({ tabValue, nameGroup, statusGroup }) {



  const {
    status,
    data: groupComission,
    error,
    isLoading,
    fetchNextPage,
    hasNextPage,
    isFetchingNextPage,
  } = useInfiniteQuery({
    queryKey: ['group-receipt-list', statusGroup, nameGroup],
    queryFn: ({ pageParam }) => getAllCommissionGroups({
      page: pageParam,
      name: nameGroup || '',
      status: statusGroup || '',
    }),
    staleTime: Infinity,
    initialPageParam: 1,
    getNextPageParam: (lastPage) => {
      if (!lastPage) return undefined;
      const nextPage = lastPage.currentPage + 1;
      return nextPage <= lastPage.totalPages ? nextPage : undefined;
    },
    refetchInterval: 6000,
  });



  return (
    <TabsContent value={tabValue} className='bg-white h-full'>

      <Card className="border-0 border-none shadow-none rounded-3xl">
        <CardContent className='py-5 px-10 '>
          <CardTitle className="flex flex-col w-full items-start justify-center gap-1 text-lf-blue">

          </CardTitle>

          {
            isLoading ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                <FaSpinner size={32} className="text-lf-blue animate-spin" />
                <span className="text-sm text-center">Carregando comissões...</span>
              </div>
            ) : (
              <div
                className="container flex flex-col gap-1 items-center justify-center mt-4 relative
                                            max-[1024px]:w-full
                                            max-[375px]:flex
              "
              >
                {status === "pending" ? (
                  <div className="flex flex-col w-full gap-4 max-[870px]:mt-12">
                    {[...Array(6)].map((_, index) => (
                      <div key={`skeleton-${index}`} className="flex w-full items-center justify-between gap-4">
                        <Skeleton className='w-full h-14 rounded-lg' />
                        <Skeleton className='w-full h-14 rounded-lg' />
                        <Skeleton className='w-full h-14 rounded-lg' />
                        <Skeleton className='w-full h-14 rounded-lg' />
                        <Skeleton className='w-full h-14 rounded-lg' />
                        <Skeleton className='w-full h-14 rounded-lg' />
                      </div>
                    ))}
                  </div>
                ) : status === "error" ? (
                  <div className="flex flex-col items-center justify-center w-full">
                    <X size={128} className="text-nr-slate-100 opacity-20" />
                    <span className="text-nr-slate-100 ">
                      {error && error.message}
                    </span>
                  </div>
                ) : (
                  groupComission?.pages.flatMap((item, pageIndex) =>
                    item?.data.length === 0 ? (
                      <div
                        key={item.data.length}
                        className="flex flex-col items-center justify-center w-full gap-2 mt-4"
                      >
                        <FileX size={64} className="text-slate-400" />
                        <span className="py-2 text-base text-slate-400">
                          Sem comissões!
                        </span>
                      </div>
                    ) : (
                      <div key={`page-${pageIndex}`} className="space-y-4 w-full">
                        {item?.data.map((item, index) => {
                          return (
                            <CardComissionGroup
                              key={`comission-group-${index + item.id}`}
                              id={`comission-${index + item.id}`}
                              date={item.publication_date}
                              name={item.name}
                              value={item.total_amount}
                              statusSelected={item.status}
                              totalComission={item.commission_ids.length}
                              selectedCard={item.id}
                            />)

                        })}
                      </div>
                    )
                  )
                )}
                {/* BUTTON LOADMORE */}
                {groupComission?.pages?.[0]?.pagination?.totalPages && groupComission.pages[0].pagination.totalPages > 0 ? (
                  <div className="w-full mt-2">
                    <Button
                      type="button"
                      variant="outline"
                      size={"lg"}
                      onClick={() => fetchNextPage()}
                      className="w-full h-10 hover:bg-gray-50"
                      disabled={!hasNextPage || isFetchingNextPage}
                    >
                      {isFetchingNextPage ? (
                        <div className="flex items-center justify-center gap-2">
                          <Loader2
                            size={24}
                            className="animate-spin text-nr-slate-100"
                          />
                          <span>Carregando mais..</span>
                        </div>
                      ) : hasNextPage ? (
                        <span>Carregar mais</span>
                      ) : (
                        <span>Não tem o que carregar...</span>
                      )}
                    </Button>
                  </div>
                ) : (
                  ''
                )}
              </div>
            )
          }


        </CardContent>
      </Card>

    </TabsContent>
  );
}